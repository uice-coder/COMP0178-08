<?php
/** AI-assisted integration tests. Run only against a disposable database. */
declare(strict_types=1);
require_once __DIR__ . '/../src/AuctionService.php';
require_once __DIR__ . '/../src/PhotoStore.php';

$dsn = getenv('TEST_DSN') ?: 'sqlite::memory:';
if (str_starts_with($dsn, 'mysql:') && !preg_match('/(?:^|;)dbname=auction_eight_test(?:;|$)/', $dsn)) {
    fwrite(STDERR, "Refusing to reset anything except the disposable auction_eight_test database.\n");
    exit(2);
}
if (!str_starts_with($dsn, 'mysql:') && $dsn !== 'sqlite::memory:') {
    fwrite(STDERR, "SQLite tests require an isolated in-memory database.\n"); exit(2);
}
$user = getenv('TEST_DB_USER') ?: 'root';
$password = getenv('TEST_DB_PASS') ?: '';
$pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
if ($mysql) {
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $pdo->exec('DROP TABLE `' . str_replace('`', '``', $table) . '`');
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
} else { $pdo->exec('PRAGMA foreign_keys=ON'); }
$pdo->exec(file_get_contents(__DIR__ . '/../sql/schema.' . ($mysql ? 'mysql' : 'sqlite') . '.sql'));
$service = new AuctionService($pdo);
$passed = 0;
$failed = 0;
function check(bool $condition, string $message): void {
    if (!$condition) { throw new RuntimeException($message); }
}
function rejects(callable $operation, string $message): void {
    try { $result = $operation(); }
    catch (PDOException $e) {
        if (str_starts_with((string)$e->getCode(), '23')) { return; }
        throw $e;
    }
    catch (DomainException|InvalidArgumentException|RuntimeException $e) { return; }
    if (isset($result) && $result === false) { return; }
    throw new RuntimeException($message);
}
function integrity_rejects(callable $operation, string $message): void {
    try { $operation(); }
    catch (PDOException $e) {
        if (str_starts_with((string)$e->getCode(), '23')) return;
        // MySQL reports a failed CHECK constraint as error 3819 under the general SQLSTATE HY000.
        if (($e->errorInfo[1] ?? null) === 3819) return;
        throw $e;
    }
    throw new RuntimeException($message);
}
function run_test(string $name, callable $operation): void {
    global $passed, $failed;
    try { $operation(); $passed++; echo "PASS $name\n"; }
    catch (Throwable $e) { $failed++; echo "FAIL $name: " . $e->getMessage() . "\n"; }
}
function uid(array $user): int { return (int)($user['id'] ?? $user['user_id'] ?? 0); }
function auction_data(int $category, array $overrides=[]): array {
    return array_replace([
        'title'=>'Integration bicycle', 'description'=>'A durable sample bicycle for integration checks.',
        'category_id'=>$category, 'starting_price'=>'10.00', 'reserve_price'=>'15.00', 'bid_increment'=>'1.00',
        'starts_at'=>gmdate('Y-m-d H:i:s', time()-60), 'ends_at'=>gmdate('Y-m-d H:i:s',time()+3600),
    ], $overrides);
}
// A valid one-colour PNG file of the given size, built without the GD extension.
function png_bytes(int $width, int $height): string {
    $chunk=fn(string $type,string $data)=>pack('N',strlen($data)).$type.$data.pack('N',crc32($type.$data));
    $pixels=str_repeat("\0".str_repeat("\xC8\x50\x28",$width),$height);
    return "\x89PNG\r\n\x1a\n".$chunk('IHDR',pack('NNCCCCC',$width,$height,8,2,0,0,0)).$chunk('IDAT',gzcompress($pixels)).$chunk('IEND','');
}
function expire(PDO $pdo, int $id): void {
    $stmt=$pdo->prepare('UPDATE Auction SET endsAt=? WHERE auctionID=?');
    $stmt->execute([gmdate('Y-m-d H:i:s',time()-1), $id]);
}

$pdo->exec("INSERT INTO Category (name,description) VALUES ('Integration category','Category used for database integration checks')");
$categories=$service->categories();
$category=(int)$categories[0]['id'];
$seller=$service->register('Seller One','seller@example.test','Test-Password-123!','seller');
$buyer=$service->register('Buyer One','buyer@example.test','Test-Password-123!','buyer');
$buyer2=$service->register('Buyer Two','buyer2@example.test','Test-Password-123!','buyer');
$both=$service->register('Both Roles','both@example.test','Test-Password-123!','both');
$sellerId=uid($seller); $buyerId=uid($buyer); $buyer2Id=uid($buyer2); $bothId=uid($both);

run_test('registration persists a password hash and roles', function()use($pdo,$buyerId,$sellerId,$bothId){
    check($buyerId>0 && $sellerId>0 && $bothId>0,'Registration did not return user IDs');
    $users=$pdo->query('SELECT * FROM User')->fetchAll();
    foreach($users as $u) {
        $hash=$u['passwordHash'] ?? '';
        check($hash !== 'Test-Password-123!' && password_verify('Test-Password-123!',$hash),'Password must be hashed with password_hash');
    }
});
run_test('core tables and attributes match the expected schema',function()use($pdo){
    // The group ER model, plus what was added afterwards: SaleOrder.completedAt, the Rating table, Auction.buyNowPrice and Auction.photoFile.
    $expected=[
        'User'=>['userID','email','firstName','lastName','passwordHash','createdAt'],
        'Buyer'=>['userID'], 'Seller'=>['userID'],
        'Category'=>['categoryID','name','description'],
        'Auction'=>['auctionID','sellerID','categoryID','title','description','itemCondition','startingPrice','reservePrice','buyNowPrice','photoFile','bidIncrement','startsAt','endsAt','status'],
        'Bid'=>['bidID','auctionID','buyerID','amount','placedAt'],
        'WatchlistEntry'=>['buyerID','auctionID','watchedAt'],
        'SaleOrder'=>['orderID','auctionID','winningBidID','status','createdAt','completedAt'],
        'Rating'=>['orderID','stars','comment','createdAt'],
    ];
    foreach($expected as $table=>$columns) {
        $statement=$pdo->query('SELECT * FROM `'.$table.'` WHERE 1=0');
        $actual=[];
        for($i=0;$i<$statement->columnCount();$i++) $actual[]=$statement->getColumnMeta($i)['name'];
        sort($actual);sort($columns);
        check($actual===$columns,'Attributes differ from the expected schema for '.$table);
    }
});
run_test('overlapping Buyer and Seller subtypes persist and enforce role foreign keys',function()use($pdo,$sellerId,$buyerId,$bothId){
    $membership=function(string $table,int $id)use($pdo):int {
        $statement=$pdo->prepare('SELECT COUNT(*) FROM `'.$table.'` WHERE userID=?');$statement->execute([$id]);return (int)$statement->fetchColumn();
    };
    check($membership('Seller',$sellerId)===1 && $membership('Buyer',$sellerId)===0,'Seller has wrong subtype membership');
    check($membership('Buyer',$buyerId)===1 && $membership('Seller',$buyerId)===0,'Buyer has wrong subtype membership');
    check($membership('Buyer',$bothId)===1 && $membership('Seller',$bothId)===1,'Both role did not create both subtype records');
    foreach(['Buyer','Seller'] as $table) {
        integrity_rejects(fn()=>$pdo->exec('INSERT INTO `'.$table.'`(userID) VALUES(999999)'),'Orphan '.$table.' subtype accepted');
        integrity_rejects(fn()=>$pdo->exec('INSERT INTO `'.$table.'`(userID) VALUES('.$bothId.')'),'Duplicate '.$table.' subtype accepted');
    }
});
run_test('registration preserves separate given and family names',function()use($pdo,$service){
    $u=$service->register('Anne Marie','names@example.test','Test-Password-123!','buyer','van Dijk');
    $statement=$pdo->prepare('SELECT firstName,lastName FROM User WHERE userID=?');$statement->execute([$u['id']]);$names=$statement->fetch();
    check($names===['firstName'=>'Anne Marie','lastName'=>'van Dijk'],'Name fields were combined or split incorrectly');
    check($u['name']==='Anne Marie van Dijk','Public display name is inconsistent');
});
run_test('authentication accepts valid credentials and rejects wrong passwords',function()use($service,$buyerId){
    check(uid($service->authenticate('buyer@example.test','Test-Password-123!'))===$buyerId,'Wrong authenticated user');
    rejects(fn()=>$service->authenticate('buyer@example.test','wrong'),'Wrong password accepted');
    rejects(fn()=>$service->authenticate('missing@example.test','wrong'),'Missing user accepted');
});
run_test('duplicate email and invalid account data are rejected',function()use($service){
    rejects(fn()=>$service->register('Duplicate','BUYER@example.test','Test-Password-123!','buyer'),'Case-insensitive duplicate email accepted');
    rejects(fn()=>$service->register('Bad','not-an-email','Test-Password-123!','buyer'),'Invalid email accepted');
    rejects(fn()=>$service->register('Bad','bad@example.test','x','buyer'),'Weak password accepted');
    rejects(fn()=>$service->register('Bad','admin@example.test','Test-Password-123!','admin'),'Unknown role accepted');
});
run_test('buyer cannot create an auction',function()use($service,$buyerId,$category){
    rejects(fn()=>$service->createAuction($buyerId,auction_data($category)),'Buyer created auction');
});
run_test('invalid auction money, timing, and categories are rejected',function()use($service,$sellerId,$category){
    foreach(['-1.00','10.001','1e3','NaN'] as $money) {
        rejects(fn()=>$service->createAuction($sellerId,auction_data($category,['starting_price'=>$money])),'Invalid money accepted: '.$money);
    }
    rejects(fn()=>$service->createAuction($sellerId,auction_data($category,['bid_increment'=>'0.00'])),'Zero increment accepted');
    rejects(fn()=>$service->createAuction($sellerId,auction_data($category,['ends_at'=>gmdate('Y-m-d H:i:s',time()-3600)])),'Past end accepted');
    rejects(fn()=>$service->createAuction($sellerId,auction_data(999999)),'Nonexistent category accepted');
});
$auctionId=$service->createAuction($sellerId,auction_data($category));
run_test('seller auction creation and search retrieve persisted records',function()use($service,$auctionId,$category){
    $a=$service->auction($auctionId);
    check($a['title']==='Integration bicycle','Auction did not persist');
    $rows=$service->browse(['q'=>'bicycle','category'=>$category]);
    check(in_array($auctionId,array_map(fn($r)=>(int)$r['id'],$rows),true),'Search/category omitted matching auction');
    check(count($service->browse(['q'=>"' OR 1=1 --"]))===0,'Search input changed query semantics');
});
run_test('price sorting uses numeric decimal order and newest uses auction identity',function()use($service,$sellerId,$buyerId,$category){
    $cheap=$service->createAuction($sellerId,auction_data($category,['title'=>'Numeric order scenario cheap','starting_price'=>'2.00','reserve_price'=>'','bid_increment'=>'0.01']));
    $dear=$service->createAuction($sellerId,auction_data($category,['title'=>'Numeric order scenario dear','starting_price'=>'10.00','reserve_price'=>'']));
    $service->placeBid($buyerId,$cheap,'2.50');
    $ids=fn(array $rows)=>array_column($rows,'id');
    check($ids($service->browse(['q'=>'Numeric order scenario','sort'=>'price_asc']))===[$cheap,$dear],'Ascending order compares decimal strings lexically');
    check($ids($service->browse(['q'=>'Numeric order scenario','sort'=>'price_desc']))===[$dear,$cheap],'Descending price order incorrect');
    check($ids($service->browse(['q'=>'Numeric order scenario','sort'=>'newest']))===[$dear,$cheap],'Newest order refers to a non-model creation timestamp');
});
run_test('role foreign keys reject a buyer as seller and a seller as bidder or watcher',function()use($pdo,$auctionId,$sellerId,$buyerId){
    integrity_rejects(function()use($pdo,$auctionId,$buyerId){
        $s=$pdo->prepare('UPDATE Auction SET sellerID=? WHERE auctionID=?');$s->execute([$buyerId,$auctionId]);
    },'Buyer-only account accepted as Auction seller');
    integrity_rejects(function()use($pdo,$auctionId,$sellerId){
        $s=$pdo->prepare('INSERT INTO Bid(auctionID,buyerID,amount,placedAt) VALUES(?,?,?,?)');$s->execute([$auctionId,$sellerId,'10.00',gmdate('Y-m-d H:i:s')]);
    },'Seller-only account accepted as Bid buyer');
    integrity_rejects(function()use($pdo,$auctionId,$sellerId){
        $s=$pdo->prepare('INSERT INTO WatchlistEntry(buyerID,auctionID,watchedAt) VALUES(?,?,?)');$s->execute([$sellerId,$auctionId,gmdate('Y-m-d H:i:s')]);
    },'Seller-only account accepted as watcher');
});
run_test('item condition and category description persist, with the final title length',function()use($service,$pdo,$sellerId,$category){
    $id=$service->createAuction($sellerId,auction_data($category,['title'=>str_repeat('T',200),'item_condition'=>'Used, excellent condition']));
    check($service->auction($id)['item_condition']==='Used, excellent condition','Item condition missing');
    check($pdo->query('SELECT description FROM Category WHERE categoryID='.(int)$category)->fetchColumn()==='Category used for database integration checks','Category description missing');
    rejects(fn()=>$service->createAuction($sellerId,auction_data($category,['title'=>str_repeat('T',201)])),'Title above final model limit accepted');
});
run_test('optional reserve and exact decimal prices survive persistence and settlement',function()use($service,$pdo,$sellerId,$buyerId,$category){
    $id=$service->createAuction($sellerId,auction_data($category,['starting_price'=>'0.29','reserve_price'=>'','bid_increment'=>'0.01']));
    $a=$service->auction($id);
    check($a['reserve_cents']===null && $a['starting_cents']===29,'Optional reserve or exact starting price lost');
    $service->placeBid($buyerId,$id,'0.29');$service->placeBid($buyerId,$id,'0.30');
    $statement=$pdo->prepare('SELECT startingPrice,reservePrice,bidIncrement FROM Auction WHERE auctionID=?');$statement->execute([$id]);$stored=$statement->fetch();
    check((string)$stored['startingPrice']==='0.29' && $stored['reservePrice']===null && (string)$stored['bidIncrement']==='0.01','Prices not stored as canonical decimals');
    $statement=$pdo->prepare('SELECT amount FROM Bid WHERE auctionID=? ORDER BY amount DESC');$statement->execute([$id]);
    check((string)$statement->fetchColumn()==='0.30','Bid amount failed exact decimal roundtrip');
    expire($pdo,$id);$service->settleDue();$a=$service->auction($id);
    check($a['status']==='sold' && (int)$a['order']['winning_cents']===30,'No-reserve auction did not award the qualifying winner');
});
run_test('seller-only and self bidding are rejected',function()use($service,$sellerId,$auctionId,$bothId,$category){
    rejects(fn()=>$service->placeBid($sellerId,$auctionId,'20.00'),'Seller role placed bid');
    $own=$service->createAuction($bothId,auction_data($category));
    rejects(fn()=>$service->placeBid($bothId,$own,'20.00'),'Seller bid on own auction');
});
run_test('starting-price and increment rules use exact cents',function()use($service,$buyerId,$buyer2Id,$auctionId){
    rejects(fn()=>$service->placeBid($buyerId,$auctionId,'9.99'),'Below starting price accepted');
    $service->placeBid($buyerId,$auctionId,'10.00');
    rejects(fn()=>$service->placeBid($buyer2Id,$auctionId,'10.99'),'Below minimum increment accepted');
    $service->placeBid($buyer2Id,$auctionId,'11.00');
    $a=$service->auction($auctionId);
    check((int)$a['current_cents']===1100 && (int)$a['bid_count']===2,'Wrong latest price/count');
});
run_test('watching is unique and removable',function()use($service,$buyerId,$auctionId){
    $service->watch($buyerId,$auctionId,true);$service->watch($buyerId,$auctionId,true);
    $watching=$service->watchlist($buyerId);
    check(count(array_filter($watching,fn($r)=>(int)$r['id']===$auctionId))===1,'Duplicate watch entry');
    $service->watch($buyerId,$auctionId,false);
    check(count($service->watchlist($buyerId))===0,'Unwatch did not remove entry');
});
run_test('watchlist composite key and references reject duplicates and orphan records',function()use($service,$pdo,$buyerId,$auctionId){
    $service->watch($buyerId,$auctionId);
    $insert=function(int $buyer,int $auction)use($pdo):void {
        $s=$pdo->prepare('INSERT INTO WatchlistEntry(buyerID,auctionID,watchedAt) VALUES(?,?,?)');$s->execute([$buyer,$auction,gmdate('Y-m-d H:i:s')]);
    };
    integrity_rejects(fn()=>$insert($buyerId,$auctionId),'Duplicate watchlist composite key accepted');
    integrity_rejects(fn()=>$insert($buyerId,999999),'Orphan watch auction accepted');
    integrity_rejects(fn()=>$insert(999999,$auctionId),'Orphan watch buyer accepted');
    $service->watch($buyerId,$auctionId,false);
});
run_test('bids generate outbid notifications and queued email',function()use($service,$buyerId){
    check(count($service->notifications($buyerId))>0,'No notification to outbid buyer');
    check(count($service->emails($buyerId))>0,'No queued outbid email');
});
run_test('future auctions cannot receive bids',function()use($service,$sellerId,$buyerId,$category){
    $id=$service->createAuction($sellerId,auction_data($category,['starts_at'=>gmdate('Y-m-d H:i:s',time()+1800)]));
    rejects(fn()=>$service->placeBid($buyerId,$id,'10.00'),'Future auction accepted a bid');
});
run_test('reserve not met produces no order',function()use($service,$pdo,$auctionId){
    expire($pdo,$auctionId);$service->settleDue();$a=$service->auction($auctionId);
    check(empty($a['order']),'Reserve failure created order');
    check($a['status']!=='open','Expired auction stayed open');
});
run_test('no-bid closure produces no order',function()use($service,$pdo,$sellerId,$category){
    $id=$service->createAuction($sellerId,auction_data($category));expire($pdo,$id);$service->settleDue();
    check(empty($service->auction($id)['order']),'No-bid auction produced an order');
});
run_test('successful closure awards highest bid exactly once',function()use($service,$pdo,$sellerId,$buyerId,$buyer2Id,$category){
    $id=$service->createAuction($sellerId,auction_data($category));
    $service->placeBid($buyerId,$id,'20.00');$service->placeBid($buyer2Id,$id,'25.00');
    expire($pdo,$id);$service->settleDue();$a=$service->auction($id,$buyer2Id);
    check(!empty($a['order']),'Winning order missing');
    check((int)$a['order']['winning_cents']===2500,'Wrong winning bid');
    check($a['order']['winner_name']==='Buyer T','Wrong winner');
    $before=$pdo->query('SELECT COUNT(*) FROM SaleOrder')->fetchColumn();
    $service->settleDue();
    check($pdo->query('SELECT COUNT(*) FROM SaleOrder')->fetchColumn()===$before,'Closure created duplicate order');
    rejects(fn()=>$service->placeBid($buyerId,$id,'30.00'),'Expired auction accepted a bid');
});
run_test('public bid and outcome labels keep given names and hide the family name',function()use($service,$pdo,$sellerId,$category){
    $buyer=$service->register('Anne Marie','bidder-privacy@example.test','Test-Password-123!','buyer','van Dijk');
    $id=$service->createAuction($sellerId,auction_data($category));
    $service->placeBid((int)$buyer['id'],$id,'20.00');
    $a=$service->auction($id);
    check($a['bids'][0]['buyer_name']==='Anne Marie V','Public bid label is not first names plus uppercase last initial');
    check($a['seller_name']==='Seller One','Seller name was unexpectedly abbreviated');
    $private=$service->user((int)$buyer['id']);
    check($private['name']==='Anne Marie van Dijk' && $private['first_name']==='Anne Marie' && $private['last_name']==='van Dijk','Private account name was abbreviated');
    $statement=$pdo->prepare('SELECT firstName,lastName FROM User WHERE userID=?');$statement->execute([$buyer['id']]);
    check($statement->fetch()===['firstName'=>'Anne Marie','lastName'=>'van Dijk'],'Canonical name fields were changed');
    expire($pdo,$id);$service->settleDue();
    check($service->auction($id)['order']['winner_name']==='Anne Marie V','Public winner label exposes the family name');
    // The public page keeps the short label. The two people in the sale see each other's full name on their own orders.
    $order=fn(int $viewer)=>array_values(array_filter($service->orders($viewer),fn($o)=>$o['auction_id']===$id));
    $sold=$order($sellerId);$bought=$order((int)$buyer['id']);
    check(count($sold)===1 && $sold[0]['role']==='sold' && $sold[0]['other_name']==='Anne Marie van Dijk','Seller did not see the full name of their buyer on the order');
    check(count($bought)===1 && $bought[0]['role']==='bought' && $bought[0]['other_name']==='Seller One','Buyer did not see the name of their seller on the order');
});
run_test('only owner may cancel and bids prevent cancellation',function()use($service,$sellerId,$buyerId,$category){
    $id=$service->createAuction($sellerId,auction_data($category));
    rejects(fn()=>$service->cancelAuction($buyerId,$id),'Non-owner cancelled auction');
    $service->cancelAuction($sellerId,$id);
    rejects(fn()=>$service->placeBid($buyerId,$id,'20.00'),'Cancelled auction accepted bid');
    $id2=$service->createAuction($sellerId,auction_data($category));$service->placeBid($buyerId,$id2,'20.00');
    rejects(fn()=>$service->cancelAuction($sellerId,$id2),'Auction with bids cancelled');
});
run_test('seller edits an unbid open listing and watchers are told; bids, other accounts and finished auctions block it',function()use($service,$pdo,$sellerId,$buyerId,$bothId,$category){
    $pdo->exec("INSERT INTO Category (name,description) VALUES ('Edit target category','Second category for the edit test')");
    $second=(int)$pdo->query("SELECT categoryID FROM Category WHERE name='Edit target category'")->fetchColumn();
    $id=$service->createAuction($sellerId,auction_data($category,['title'=>'Edit me lamp','item_condition'=>'Used']));
    $service->watch($buyerId,$id);
    $before=count($service->notifications($buyerId));
    $new=['title'=>'  Edited lamp  ','description'=>'A corrected description for the lamp.','item_condition'=>'','category_id'=>$second];
    $service->updateAuction($sellerId,$id,$new);
    $a=$service->auction($id);
    check($a['title']==='Edited lamp' && $a['description']==='A corrected description for the lamp.' && $a['item_condition']===null && $a['category_id']===$second,'Edit was not saved');
    check($a['starting_cents']===1000 && $a['reserve_cents']===1500 && $a['status']==='open' && $a['seller_id']===$sellerId,'Edit changed a price, the status or the seller');
    $notices=$service->notifications($buyerId);
    check(count($notices)===$before+1 && $notices[0]['kind']==='updated' && $notices[0]['message']==='Edited lamp was updated by its seller.','Watcher was not told about the edit');
    $service->updateAuction($sellerId,$id,$new);
    check(count($service->notifications($buyerId))===$before+1,'Saving without a change notified the watcher again');
    rejects(fn()=>$service->updateAuction($bothId,$id,$new),'Another seller edited the listing');
    rejects(fn()=>$service->updateAuction($buyerId,$id,$new),'A buyer edited the listing');
    foreach([['title'=>'ab'],['description'=>'short'],['item_condition'=>str_repeat('x',101)],['category_id'=>999999]] as $bad) {
        rejects(fn()=>$service->updateAuction($sellerId,$id,array_replace($new,$bad)),'Invalid edit accepted: '.json_encode(array_keys($bad)));
    }
    $service->placeBid($buyerId,$id,'10.00');
    rejects(fn()=>$service->updateAuction($sellerId,$id,array_replace($new,['title'=>'After a bid'])),'Listing edited after its first bid');
    $ended=$service->createAuction($sellerId,auction_data($category,['title'=>'Edit ended']));expire($pdo,$ended);
    rejects(fn()=>$service->updateAuction($sellerId,$ended,array_replace($new,['title'=>'After the end'])),'Expired listing edited');
    $gone=$service->createAuction($sellerId,auction_data($category,['title'=>'Edit cancelled']));$service->cancelAuction($sellerId,$gone);
    rejects(fn()=>$service->updateAuction($sellerId,$gone,array_replace($new,['title'=>'After cancelling'])),'Cancelled listing edited');
    check($service->auction($id)['title']==='Edited lamp' && $service->auction($ended)['title']==='Edit ended','A rejected edit changed a listing');
});
run_test('foreign keys prevent orphan bids',function()use($pdo,$buyerId){
    rejects(function()use($pdo,$buyerId){
        $s=$pdo->prepare('INSERT INTO Bid (auctionID,buyerID,amount,placedAt) VALUES (?,?,?,?)');
        $s->execute([999999,$buyerId,'10.00',gmdate('Y-m-d H:i:s')]);
    },'Orphan bid accepted');
});

run_test('order winning bid must belong to the same auction',function()use($service,$pdo,$sellerId,$buyerId,$category){
    $one=$service->createAuction($sellerId,auction_data($category));
    $two=$service->createAuction($sellerId,auction_data($category));
    $bid=$service->placeBid($buyerId,$one,'20.00');
    try {
        $s=$pdo->prepare('INSERT INTO SaleOrder(auctionID,winningBidID,status,createdAt) VALUES(?,?,?,?)');
        $s->execute([$two,$bid,'awaiting_payment',gmdate('Y-m-d H:i:s')]);
    } catch(PDOException $e) {
        check(str_starts_with((string)$e->getCode(),'23'),'Not an integrity rejection');return;
    }
    throw new RuntimeException('Order accepted a winning bid from a different auction');
});
run_test('sale order auction and winning bid cardinalities are unique',function()use($service,$pdo,$sellerId,$buyerId,$category){
    $one=$service->createAuction($sellerId,auction_data($category));
    $first=$service->placeBid($buyerId,$one,'20.00');$second=$service->placeBid($buyerId,$one,'21.00');
    expire($pdo,$one);$service->settleDue();
    integrity_rejects(function()use($pdo,$one,$first){
        $s=$pdo->prepare('INSERT INTO SaleOrder(auctionID,winningBidID,status,createdAt) VALUES(?,?,?,?)');$s->execute([$one,$first,'awaiting_payment',gmdate('Y-m-d H:i:s')]);
    },'Multiple SaleOrders for the same auction accepted');
    $statement=$pdo->prepare('SELECT winningBidID FROM SaleOrder WHERE auctionID=?');$statement->execute([$one]);
    check((int)$statement->fetchColumn()===$second,'Order failed to select the highest bid');
});
run_test('collaborative recommendations follow overlapping bidder history',function()use($service,$sellerId,$buyerId,$buyer2Id,$category){
    $shared=$service->createAuction($sellerId,auction_data($category,['title'=>'Shared interest']));
    $service->placeBid($buyerId,$shared,'10.00');$service->placeBid($buyer2Id,$shared,'11.00');
    $candidate=$service->createAuction($sellerId,auction_data($category,['title'=>'Recommended candidate']));
    $service->placeBid($buyer2Id,$candidate,'10.00');
    $recs=$service->recommendations($buyerId);
    $ids=array_map(fn($r)=>(int)$r['id'],$recs);
    check(in_array($candidate,$ids,true),'No collaborative candidate from overlapping bidder history');
    check(!in_array($shared,$ids,true),'Already-bid auction recommended');
});
run_test('recommendations match peers by category, rank shared auctions higher and skip unrelated buyers',function()use($service,$pdo,$sellerId){
    $cat=function(string $name)use($pdo):int{$pdo->prepare('INSERT INTO Category(name,description) VALUES(?,?)')->execute([$name,'Recommendation check']);return (int)$pdo->lastInsertId();};
    $hobby=$cat('Rec hobby');$garden=$cat('Rec garden');$music=$cat('Rec music');
    $person=fn(string $tag)=>(int)$service->register('Rec',$tag.'@example.test','RecCheckPass!2026','buyer',$tag)['id'];
    $me=$person('me');$categoryPeer=$person('categorypeer');$auctionPeer=$person('auctionpeer');$stranger=$person('stranger');
    $list=fn(int $category,string $title)=>$service->createAuction($sellerId,auction_data($category,['title'=>$title]));
    $mine=$list($hobby,'Rec mine');$sameSort=$list($hobby,'Rec same sort');$peerOther=$list($garden,'Rec peer other');
    $strong=$list($music,'Rec strong peer pick');$unrelated=$list($garden,'Rec unrelated');
    $service->placeBid($me,$mine,'10.00');
    // Shares only the category with $me: bids on a different hobby auction and on a garden auction.
    $service->placeBid($categoryPeer,$sameSort,'10.00');$service->placeBid($categoryPeer,$peerOther,'10.00');
    // Shares the exact auction with $me, so this peer's other pick must rank first.
    $service->placeBid($auctionPeer,$mine,'11.00');$service->placeBid($auctionPeer,$strong,'10.00');
    // Bids only in a category $me never touched: not a peer.
    $service->placeBid($stranger,$unrelated,'10.00');
    $recs=$service->recommendations($me);$ids=array_map(fn($r)=>(int)$r['id'],$recs);
    check($ids===[$strong,$sameSort,$peerOther],'Unexpected recommendation order: '.json_encode($ids));
    check(array_map(fn($r)=>$r['score'],$recs)===[3,1,1],'Unexpected similarity scores');
    check(!in_array($unrelated,$ids,true),'Auction from an unrelated buyer recommended');
    check(!in_array($mine,$ids,true),'Already-bid auction recommended');
    $pdo->prepare("UPDATE Auction SET status='cancelled' WHERE auctionID=?")->execute([$strong]);
    check(!in_array($strong,array_map(fn($r)=>(int)$r['id'],$service->recommendations($me)),true),'Closed auction recommended');
});
run_test('bid standings report winning, outbid, won, lost and unsold for each auction',function()use($service,$pdo,$sellerId,$category){
    $person=fn(string $tag)=>(int)$service->register('Stand',$tag.'@example.test','StandCheckPass!2026','buyer',$tag)['id'];
    $me=$person('standme');$other=$person('standother');
    $list=fn(string $title)=>$service->createAuction($sellerId,auction_data($category,['title'=>$title]));
    $leading=$list('Stand leading');$behind=$list('Stand behind');$won=$list('Stand won');$lost=$list('Stand lost');$short=$list('Stand below reserve');
    // Still running: $me leads one auction with a second bid of their own, and is outbid on the other.
    $service->placeBid($me,$leading,'10.00');$service->placeBid($other,$leading,'11.00');$service->placeBid($me,$leading,'12.50');
    $service->placeBid($me,$behind,'10.00');$service->placeBid($other,$behind,'14.00');
    // Finished: one won, one lost, and one whose only bid stayed below the £15 reserve.
    $service->placeBid($other,$won,'15.00');$service->placeBid($me,$won,'16.00');
    $service->placeBid($me,$lost,'15.00');$service->placeBid($other,$lost,'16.00');
    $service->placeBid($me,$short,'10.00');
    foreach([$won,$lost,$short] as $id) expire($pdo,$id);
    $service->settleDue();
    $rows=$service->bidStandings($me);$by=[];foreach($rows as $r) $by[$r['id']]=$r;
    check(count($rows)===5 && count($by)===5,'Expected one row per auction with a bid, got '.count($rows));
    check($by[$leading]['standing']==='winning' && $by[$leading]['your_max_cents']===1250 && $by[$leading]['current_cents']===1250 && $by[$leading]['your_bid_count']===2,'Leading bidder not reported as winning');
    check($by[$behind]['standing']==='outbid' && $by[$behind]['your_max_cents']===1000 && $by[$behind]['current_cents']===1400 && $by[$behind]['min_bid_cents']===1500,'Outbid bidder not reported as outbid');
    check($by[$won]['standing']==='won' && $by[$won]['current_cents']===1600,'Winning bidder of a sold auction not reported as won');
    check($by[$lost]['standing']==='lost' && $by[$lost]['your_max_cents']===1500,'Losing bidder of a sold auction not reported as lost');
    check($by[$short]['standing']==='unsold','A bid below the reserve was not reported as unsold');
    check(array_map(fn($r)=>$r['running'],$rows)===[true,true,false,false,false],'Running auctions are not listed first');
    $theirs=[];foreach($service->bidStandings($other) as $r) $theirs[$r['id']]=$r['standing'];
    check($theirs==[$leading=>'outbid',$behind=>'winning',$won=>'lost',$lost=>'won'],'Second bidder saw the wrong standings: '.json_encode($theirs));
    rejects(fn()=>$service->bidStandings($sellerId),'A seller-only account could read bid standings');
});
run_test('watchlist lists only the buyer\'s watched auctions with current prices, running ones first',function()use($service,$pdo,$sellerId,$category){
    $person=fn(string $tag)=>(int)$service->register('Watch',$tag.'@example.test','WatchCheckPass!2026','buyer',$tag)['id'];
    $me=$person('watchme');$other=$person('watchother');
    $list=fn(string $title,int $seconds)=>$service->createAuction($sellerId,auction_data($category,['title'=>$title,'ends_at'=>gmdate('Y-m-d H:i:s',time()+$seconds)]));
    // Created in a different order from their end times, so the order cannot come from the auction IDs.
    $later=$list('Watch later',7200);$sooner=$list('Watch sooner',3600);$ended=$list('Watch ended',1800);$notMine=$list('Watch not mine',3600);
    foreach([$later,$sooner,$ended] as $id) $service->watch($me,$id);
    $service->watch($other,$notMine);
    $service->placeBid($other,$sooner,'12.00');
    expire($pdo,$ended);$service->settleDue();
    $ids=fn(int $user)=>array_map(fn($r)=>$r['id'],$service->watchlist($user));
    $rows=$service->watchlist($me);
    check($ids($me)===[$sooner,$later,$ended],'Watchlist contents or order wrong: '.json_encode($ids($me)));
    check($rows[0]['current_cents']===1200 && $rows[0]['bid_count']===1 && $rows[0]['min_bid_cents']===1300,'Watched auction did not show the latest bid');
    check($rows[1]['current_cents']===1000 && $rows[1]['bid_count']===0,'Unbid watched auction did not show its starting price');
    check($rows[2]['status']==='unsold','Ended watched auction did not show its outcome');
    check($ids($other)===[$notMine],'Another buyer\'s watchlist was mixed in');
    $service->watch($me,$later,false);
    check($ids($me)===[$sooner,$ended],'Removed auction stayed on the watchlist');
    rejects(fn()=>$service->watchlist($sellerId),'A seller-only account could read a watchlist');
});
run_test('watchlist reports running, won, sold, unsold and cancelled for each watched auction',function()use($service,$pdo,$sellerId,$category){
    $person=fn(string $tag)=>(int)$service->register('Outcome',$tag.'@example.test','OutcomeCheckPass!2026','buyer',$tag)['id'];
    $me=$person('outcomeme');$other=$person('outcomeother');
    $list=fn(string $title)=>$service->createAuction($sellerId,auction_data($category,['title'=>$title]));
    $running=$list('Outcome running');$won=$list('Outcome won');$sold=$list('Outcome sold');$short=$list('Outcome below reserve');$unbid=$list('Outcome no bids');$cancelled=$list('Outcome cancelled');
    foreach([$running,$won,$sold,$short,$unbid,$cancelled] as $id) $service->watch($me,$id);
    // $other also watches the auction that $me wins, to see it from the losing side.
    $service->watch($other,$won);
    $service->placeBid($other,$won,'15.00');$service->placeBid($me,$won,'16.00');
    // $me only watches this one; $other buys it. The next bid stays below the £15 reserve.
    $service->placeBid($other,$sold,'17.00');
    $service->placeBid($me,$short,'10.00');
    $service->cancelAuction($sellerId,$cancelled);
    foreach([$won,$sold,$short,$unbid] as $id) expire($pdo,$id);
    $outcomes=fn(int $user)=>array_column($service->watchlist($user),'outcome','id');
    check($outcomes($me)[$won]==='closing','An auction past its end time was not reported as closing before it was settled');
    $service->settleDue();
    $mine=$outcomes($me);
    check($mine==[$running=>'running',$won=>'won',$sold=>'sold',$short=>'unsold',$unbid=>'unsold',$cancelled=>'cancelled'],'Watcher saw the wrong outcomes: '.json_encode($mine));
    $rows=[];foreach($service->watchlist($me) as $r) $rows[$r['id']]=$r;
    check($rows[$won]['winner_id']===$me && $rows[$sold]['winner_id']===$other,'The winner was not read from the order');
    check($rows[$running]['winner_id']===null && $rows[$short]['winner_id']===null && $rows[$cancelled]['winner_id']===null,'An auction without an order reported a winner');
    check($rows[$sold]['current_cents']===1700 && $rows[$short]['bid_count']===1 && $rows[$unbid]['bid_count']===0,'Outcome rows lost their price or bid count');
    check($outcomes($other)==[$won=>'sold'],'The losing watcher did not see the auction as sold to someone else');
});
run_test('orders show both parties and only the seller can complete an order, once',function()use($service,$pdo,$sellerId,$buyerId,$buyer2Id,$bothId,$category){
    $title='Order completion 51973';
    $id=$service->createAuction($sellerId,auction_data($category,['title'=>$title]));
    $service->placeBid($buyer2Id,$id,'18.00');$service->placeBid($buyerId,$id,'20.00');
    expire($pdo,$id);$service->settleDue();
    $find=fn(int $user)=>array_values(array_filter($service->orders($user),fn($o)=>$o['auction_id']===$id));
    $mine=$find($buyerId);$sold=$find($sellerId);
    check(count($mine)===1 && $mine[0]['role']==='bought' && $mine[0]['order_status']==='awaiting_payment' && $mine[0]['winning_cents']===2000,'Winning buyer did not see the order as bought');
    check($mine[0]['other_name']==='Seller One' && $mine[0]['other_email']==='seller@example.test','Buyer did not see the seller as the other party');
    check(count($sold)===1 && $sold[0]['role']==='sold' && $sold[0]['other_name']==='Buyer One' && $sold[0]['other_email']==='buyer@example.test','Seller did not see the buyer as the other party');
    // The losing bidder and an unrelated seller are not part of the sale.
    check($find($buyer2Id)===[] && $find($bothId)===[],'A user outside the sale could see the order');
    $orderId=$mine[0]['order_id'];
    rejects(fn()=>$service->completeOrder($buyerId,$orderId),'The buyer completed their own order');
    rejects(fn()=>$service->completeOrder($bothId,$orderId),'Another seller completed the order');
    rejects(fn()=>$service->completeOrder($sellerId,$orderId+100000),'A missing order was completed');
    check($find($sellerId)[0]['order_status']==='awaiting_payment','A rejected request changed the order');
    check($find($sellerId)[0]['completed_at']===null,'An unpaid order already had a payment time');
    // The database itself refuses a completed order without a payment time, and a payment time on an unpaid order.
    integrity_rejects(fn()=>$pdo->exec("UPDATE SaleOrder SET status='completed' WHERE orderID=".$orderId),'Completed order without a payment time accepted');
    integrity_rejects(fn()=>$pdo->exec("UPDATE SaleOrder SET completedAt='2026-01-01 00:00:00' WHERE orderID=".$orderId),'Payment time on an unpaid order accepted');
    $service->completeOrder($sellerId,$orderId);
    check($find($buyerId)[0]['order_status']==='completed' && $find($sellerId)[0]['order_status']==='completed','Order was not completed for both parties');
    $paidAt=$find($buyerId)[0]['completed_at'];
    check(is_string($paidAt) && $paidAt>=$find($buyerId)[0]['created_at'] && $paidAt<=gmdate('Y-m-d H:i:s'),'Payment time was not recorded: '.json_encode($paidAt));
    rejects(fn()=>$service->completeOrder($sellerId,$orderId),'An order was completed twice');
    check($find($sellerId)[0]['completed_at']===$paidAt,'A rejected second completion changed the payment time');
    $notices=array_filter($service->notifications($buyerId),fn($n)=>$n['kind']==='order_completed' && (int)$n['auction_id']===$id);
    check(count($notices)===1,'Buyer should receive exactly one completion notice, got '.count($notices));
    $emails=array_filter($service->emails($buyerId),fn($e)=>str_contains($e['body'],'confirmed your payment of £20.00 for '.$title));
    check(count($emails)===1,'Completion email was not queued exactly once');
    check(!str_contains(json_encode($service->notifications($buyer2Id)),'confirmed your payment'),'Losing bidder received a completion notice');
});
run_test('the buyer of a completed order rates its seller once, and the seller\'s average follows',function()use($service,$pdo,$sellerId,$buyerId,$buyer2Id,$bothId,$category){
    // Sells one auction to the given buyer and returns [auction ID, order ID].
    $sell=function(string $title,int $winner)use($service,$pdo,$sellerId,$category): array {
        $id=$service->createAuction($sellerId,auction_data($category,['title'=>$title]));
        $service->placeBid($winner,$id,'20.00');expire($pdo,$id);$service->settleDue();
        foreach($service->orders($sellerId) as $o) if($o['auction_id']===$id) return [$id,$o['order_id']];
        throw new RuntimeException('No order was created for '.$title);
    };
    $none=['count'=>0,'average'=>null];
    check($service->sellerRating($sellerId)===$none,'A seller started with ratings');
    [$firstAuction,$first]=$sell('Rated sale 40417',$buyerId);
    [,$second]=$sell('Rated sale 40418',$buyer2Id);
    // Not before the seller has confirmed payment.
    rejects(fn()=>$service->rateOrder($buyerId,$first,5),'An unpaid order was rated');
    $service->completeOrder($sellerId,$first);$service->completeOrder($sellerId,$second);
    rejects(fn()=>$service->rateOrder($buyer2Id,$first,5),'Another buyer rated the order');
    rejects(fn()=>$service->rateOrder($sellerId,$first,5),'The seller rated their own sale');
    rejects(fn()=>$service->rateOrder($buyerId,$first+100000,5),'A missing order was rated');
    foreach([0,6,-1] as $stars) rejects(fn()=>$service->rateOrder($buyerId,$first,$stars),'A rating of '.$stars.' stars was accepted');
    rejects(fn()=>$service->rateOrder($buyerId,$first,5,str_repeat('x',501)),'A comment over 500 characters was accepted');
    check($service->sellerRating($sellerId)===$none,'A rejected rating was counted');
    $find=fn(int $user,int $order)=>array_values(array_filter($service->orders($user),fn($o)=>$o['order_id']===$order))[0];
    check($find($buyerId,$first)['rating_stars']===null && $find($buyerId,$first)['rating_comment']===null,'An unrated order showed a rating');
    $service->rateOrder($buyerId,$first,5,'  Quick and friendly.  ');
    rejects(fn()=>$service->rateOrder($buyerId,$first,1),'An order was rated twice');
    check($service->sellerRating($sellerId)===['count'=>1,'average'=>5.0],'One rating of 5 was not the average');
    $service->rateOrder($buyer2Id,$second,2);
    check($service->sellerRating($sellerId)===['count'=>2,'average'=>3.5],'Average of 5 and 2: '.json_encode($service->sellerRating($sellerId)));
    check($service->sellerRating($bothId)===$none,'Another seller received the ratings');
    check($service->auction($firstAuction)['seller_rating']===['count'=>2,'average'=>3.5],'The listing did not carry its seller\'s rating');
    // Both people in the sale see the rating on the order; the comment is stored trimmed, and an empty one as NULL.
    foreach([$buyerId,$sellerId] as $user) {
        $order=$find($user,$first);
        check($order['rating_stars']===5 && $order['rating_comment']==='Quick and friendly.','Rating missing from the order for user '.$user);
    }
    check($find($sellerId,$second)['rating_stars']===2 && $find($sellerId,$second)['rating_comment']===null,'Rating without a comment was not stored as such');
    $notices=array_values(array_filter($service->notifications($sellerId),fn($n)=>$n['kind']==='rated'));
    check(count($notices)===2 && str_contains($notices[1]['message'],'The buyer of Rated sale 40417 rated you 5 out of 5.'),'Seller was not told about each rating once');
    check(!str_contains(json_encode($service->notifications($buyer2Id)),'rated you'),'A buyer received a rating notice');
    // The database itself allows one rating per order, of 1 to 5 stars, for an existing order.
    integrity_rejects(fn()=>$pdo->exec("INSERT INTO Rating(orderID,stars,createdAt) VALUES($first,3,'2026-01-01 00:00:00')"),'Second rating for one order accepted');
    integrity_rejects(fn()=>$pdo->exec("UPDATE Rating SET stars=6 WHERE orderID=$first"),'Six stars accepted');
    integrity_rejects(fn()=>$pdo->exec("UPDATE Rating SET stars=0 WHERE orderID=$first"),'Zero stars accepted');
    integrity_rejects(fn()=>$pdo->exec("INSERT INTO Rating(orderID,stars,createdAt) VALUES(999999,3,'2026-01-01 00:00:00')"),'Rating for a missing order accepted');
});
run_test('a buy-now price must be above the starting price and at least the reserve',function()use($service,$pdo,$sellerId,$category){
    // auction_data starts at £10.00 with a reserve of £15.00.
    $make=fn(array $changes)=>$service->createAuction($sellerId,auction_data($category,$changes));
    foreach(['10.00','9.99','0','abc','12.345'] as $bad) rejects(fn()=>$make(['buy_now_price'=>$bad]),'Buy-now price '.$bad.' was accepted');
    rejects(fn()=>$make(['buy_now_price'=>'14.99']),'Buy-now price below the reserve was accepted');
    check($service->auction($make([]))['buy_now_cents']===null,'An auction without a buy-now price reported one');
    $id=$make(['buy_now_price'=>'15']); // equal to the reserve is allowed
    check($service->auction($id)['buy_now_cents']===1500,'Buy-now price was not stored');
    check($service->auction($make(['reserve_price'=>'','buy_now_price'=>'10.01']))['buy_now_cents']===1001,'Buy-now price just above the start was refused');
    $listed=array_values(array_filter($service->browse(),fn($a)=>$a['id']===$id));
    check(count($listed)===1 && $listed[0]['buy_now_cents']===1500,'Browse did not carry the buy-now price');
    // The database itself refuses a buy-now price at or below the start, or below the reserve.
    integrity_rejects(fn()=>$pdo->exec("UPDATE Auction SET buyNowPrice='10.00' WHERE auctionID=$id"),'Buy-now price equal to the starting price accepted');
    integrity_rejects(fn()=>$pdo->exec("UPDATE Auction SET buyNowPrice='14.00' WHERE auctionID=$id"),'Buy-now price below the reserve accepted');
});
run_test('buy now sells the auction at once and stores the purchase as the winning bid',function()use($service,$pdo,$sellerId,$buyerId,$buyer2Id,$bothId,$category){
    $title='Buy now sale 61834';
    $id=$service->createAuction($sellerId,auction_data($category,['title'=>$title,'buy_now_price'=>'50.00']));
    $service->watch($bothId,$id,true);
    $service->placeBid($buyer2Id,$id,'12.00');
    // Ordinary bids stay below the buy-now price.
    $capped=function(int $bidder,int $auction,string $amount,string $price)use($service){
        try { $service->placeBid($bidder,$auction,$amount); }
        catch(DomainException $e) { check(str_contains($e->getMessage(),'buy-now price of £'.$price),'Unexpected message: '.$e->getMessage());return; }
        throw new RuntimeException('A bid of £'.$amount.' was accepted although the buy-now price is £'.$price);
    };
    $capped($buyerId,$id,'50.00','50.00');$capped($buyerId,$id,'60.00','50.00');
    $service->placeBid($buyerId,$id,'49.99');
    // Who may not buy, and when.
    rejects(fn()=>$service->buyNow($sellerId,$id),'The seller bought their own item');
    rejects(fn()=>$service->buyNow($buyerId,$id+100000),'A missing auction was bought');
    $plain=$service->createAuction($sellerId,auction_data($category));
    rejects(fn()=>$service->buyNow($buyerId,$plain),'An auction without a buy-now price was bought');
    $future=$service->createAuction($sellerId,auction_data($category,['buy_now_price'=>'50.00','starts_at'=>gmdate('Y-m-d H:i:s',time()+600)]));
    rejects(fn()=>$service->buyNow($buyerId,$future),'An auction that has not started was bought');
    $late=$service->createAuction($sellerId,auction_data($category,['buy_now_price'=>'50.00']));expire($pdo,$late);
    rejects(fn()=>$service->buyNow($buyerId,$late),'An auction past its end time was bought');
    $open=$service->auction($id);
    check($open['status']==='open' && $open['bid_count']===2 && $open['order']===null,'A rejected purchase changed the auction');
    // The purchase.
    $before=gmdate('Y-m-d H:i:s');
    $orderId=$service->buyNow($buyer2Id,$id);
    $a=$service->auction($id);
    check($a['status']==='sold' && $a['bid_count']===3 && $a['current_cents']===5000,'Auction was not sold at the buy-now price');
    check($a['ends_at']>=$before && $a['ends_at']<=gmdate('Y-m-d H:i:s'),'The auction did not end at the time of the sale: '.$a['ends_at']);
    check((int)$a['order']['id']===$orderId && $a['order']['winning_cents']===5000 && $a['order']['bought_now']===true,'The order was not marked as a buy-now sale');
    check((int)$a['bids'][0]['buyer_id']===$buyer2Id && $a['bids'][0]['amount_cents']===5000,'The purchase was not stored as the highest bid');
    $mine=array_values(array_filter($service->orders($buyer2Id),fn($o)=>$o['auction_id']===$id));
    check(count($mine)===1 && $mine[0]['order_id']===$orderId && $mine[0]['role']==='bought' && $mine[0]['winning_cents']===5000,'Buyer did not get the order');
    check($mine[0]['order_status']==='awaiting_payment' && $mine[0]['other_email']==='seller@example.test','The order was not awaiting payment to the seller');
    // The buyer's lists agree: the buyer won, the other bidder lost, the watcher sees it sold.
    $standing=fn(int $bidder)=>array_values(array_filter($service->bidStandings($bidder),fn($r)=>$r['id']===$id))[0]['standing'];
    check($standing($buyer2Id)==='won' && $standing($buyerId)==='lost','My Bids standings were wrong after a buy-now sale');
    check(array_values(array_filter($service->watchlist($bothId),fn($r)=>$r['id']===$id))[0]['outcome']==='sold','Watcher did not see the sale');
    // The auction is closed for good, and a later settlement run leaves it alone.
    rejects(fn()=>$service->buyNow($buyerId,$id),'A sold auction was bought again');
    try { $service->placeBid($buyerId,$id,'49.99');throw new RuntimeException('A bid was accepted after the buy-now sale'); }
    catch(DomainException $e) { check($e->getMessage()==='This auction has ended.','A late bid was refused for another reason: '.$e->getMessage()); }
    $service->settleDue();
    $count=$pdo->prepare('SELECT COUNT(*) FROM SaleOrder WHERE auctionID=?');$count->execute([$id]);
    check((int)$count->fetchColumn()===1,'Settlement created a second order');
    // Everyone involved hears the outcome once: the buyer, the seller, the other bidder and the watcher.
    $about=fn(int $user)=>array_values(array_filter($service->notifications($user),
        fn($n)=>(int)$n['auction_id']===$id && in_array($n['kind'],['won','sold','unsold'],true)));
    $expected=[
        $buyer2Id=>['won','You bought it! '.$title.' sold for £50.00 with Buy now.'],
        $sellerId=>['sold','Your auction '.$title.' sold for £50.00 with Buy now.'],
        $buyerId=>['sold',$title.' sold for £50.00 with Buy now.'],
        $bothId=>['sold',$title.' sold for £50.00 with Buy now.'],
    ];
    foreach($expected as $user=>[$kind,$message]) {
        $notices=$about($user);
        check(count($notices)===1 && $notices[0]['kind']===$kind && $notices[0]['message']===$message,'Outcome notice for user '.$user.': '.json_encode($notices));
    }
    // From here the order is like any other: the seller can confirm payment.
    $service->completeOrder($sellerId,$orderId);
    check(array_values(array_filter($service->orders($buyer2Id),fn($o)=>$o['auction_id']===$id))[0]['order_status']==='completed','A buy-now order could not be completed');
    // An auction won by an ordinary bid is not a buy-now sale, even when it has a buy-now price.
    $ordinary=$service->createAuction($sellerId,auction_data($category,['buy_now_price'=>'50.00']));
    $service->placeBid($buyerId,$ordinary,'20.00');expire($pdo,$ordinary);$service->settleDue();
    check($service->auction($ordinary)['order']['bought_now']===false,'An ordinary sale was marked as a buy-now sale');
    // When the next bid would reach the buy-now price, only Buy now is left.
    $tight=$service->createAuction($sellerId,auction_data($category,['reserve_price'=>'','bid_increment'=>'5.00','buy_now_price'=>'12.00']));
    $service->placeBid($buyerId,$tight,'10.00');
    $capped($buyer2Id,$tight,'11.00','12.00');
    $service->buyNow($buyer2Id,$tight);
    $sold=$service->auction($tight);
    check($sold['status']==='sold' && $sold['current_cents']===1200 && $sold['order']['bought_now']===true,'Buy now failed when no ordinary bid was left');
    // An auction bought in the second it starts still ends after its start.
    $instant=$service->createAuction($sellerId,auction_data($category,['buy_now_price'=>'50.00','starts_at'=>gmdate('Y-m-d H:i:s')]));
    $service->buyNow($buyerId,$instant);
    $bought=$service->auction($instant);
    check($bought['status']==='sold' && $bought['ends_at']>$bought['starts_at'],'An auction bought in its first second was not sold cleanly');
});
run_test('notification and email lists remain scoped to the recipient',function()use($service,$buyerId,$buyer2Id,$bothId,$sellerId,$category){
    $marker='Private watch notification 72851';
    $id=$service->createAuction($sellerId,auction_data($category,['title'=>$marker]));
    $service->watch($bothId,$id,true);$service->placeBid($buyer2Id,$id,'10.00');
    check(str_contains(json_encode($service->emails($bothId)),$marker),'Watcher did not receive queued email');
    check(!str_contains(json_encode($service->emails($buyerId)),$marker),'Another user could read watcher email');
    check(!str_contains(json_encode($service->notifications($buyerId)),$marker),'Another user could read watcher notification');
    $service->markRead($buyerId);
    foreach($service->notifications($buyerId) as $notice) {
        check(!empty($notice['read_at']),'Notice stayed unread');
    }
    $other=$service->notifications($bothId);
    check(count($other)>0 && empty($other[0]['read_at']),'Mark-read changed another recipient');
});
run_test('unread count covers only the user\'s own unread notifications and clears when they are marked read',function()use($service,$sellerId,$category){
    $person=fn(string $tag)=>(int)$service->register('Unread',$tag.'@example.test','UnreadCheckPass!2026','buyer',$tag)['id'];
    $me=$person('unreadme');$other=$person('unreadother');
    check($service->unreadCount($me)===0,'A new account started with unread notifications');
    $id=$service->createAuction($sellerId,auction_data($category,['title'=>'Unread count lamp']));
    // Each bid after the first notifies the buyer it outbids: $me is outbid twice, $other once.
    $service->placeBid($me,$id,'10.00');$service->placeBid($other,$id,'11.00');
    $service->placeBid($me,$id,'12.00');$service->placeBid($other,$id,'13.00');
    check($service->unreadCount($me)===2 && $service->unreadCount($other)===1,'Unread counts wrong: '.$service->unreadCount($me).' and '.$service->unreadCount($other));
    $service->markRead($me);
    check($service->unreadCount($me)===0,'Marking as read did not clear the count');
    check($service->unreadCount($other)===1,'Marking as read changed another user\'s count');
    $service->placeBid($me,$id,'14.00');
    check($service->unreadCount($other)===2 && $service->unreadCount($me)===0,'A new notification was not counted for its recipient only');
    check(count($service->notifications($me))===2,'Marking as read removed notifications');
    check($service->unreadCount(999999)===0,'An unknown user had unread notifications');
});

run_test('an auction keeps the file name of its photo; an edit replaces or removes it, and no two auctions share a file',function()use($service,$pdo,$sellerId,$buyerId,$category){
    $one=str_repeat('a',32).'.jpg';$two=str_repeat('b',32).'.png';
    $id=$service->createAuction($sellerId,auction_data($category,['title'=>'Photo listing 70411','photo_file'=>$one]));
    $a=$service->auction($id);
    check($a['photo_file']===$one,'The photo file name was not stored');
    $plain=$service->createAuction($sellerId,auction_data($category,['title'=>'No photo listing 70411']));
    check($service->auction($plain)['photo_file']===null,'An auction without a photo reported one');
    $listed=array_values(array_filter($service->browse(),fn($row)=>$row['id']===$id));
    check(count($listed)===1 && $listed[0]['photo_file']===$one,'Browse did not carry the photo');
    // Only the names that PhotoStore gives out are accepted.
    foreach(['../../etc/passwd','photo.php','a.jpg',str_repeat('a',32).'.gif',str_repeat('A',32).'.jpg',['x']] as $bad) {
        rejects(fn()=>$service->createAuction($sellerId,auction_data($category,['photo_file'=>$bad])),'Photo name accepted: '.json_encode($bad));
    }
    $same=['title'=>$a['title'],'description'=>$a['description'],'item_condition'=>(string)$a['item_condition'],'category_id'=>$a['category_id']];
    $service->watch($buyerId,$id);
    $before=count($service->notifications($buyerId));
    // An edit that does not mention the photo leaves it alone.
    check($service->updateAuction($sellerId,$id,$same)===null && $service->auction($id)['photo_file']===$one,'An edit without a photo change touched the photo');
    check(count($service->notifications($buyerId))===$before,'An unchanged edit notified the watcher');
    // Replacing reports the file that is no longer used, and tells the watchers.
    check($service->updateAuction($sellerId,$id,$same+['photo_file'=>$two])===$one,'Replacing the photo did not report the old file');
    check($service->auction($id)['photo_file']===$two,'The new photo was not stored');
    check(count($service->notifications($buyerId))===$before+1,'The watcher was not told about the new photo');
    check($service->updateAuction($sellerId,$id,$same+['photo_file'=>$two])===null,'Saving the same photo again reported a file to delete');
    check($service->updateAuction($sellerId,$id,$same+['photo_file'=>null])===$two && $service->auction($id)['photo_file']===null,'Removing the photo failed');
    rejects(fn()=>$service->updateAuction($sellerId,$id,$same+['photo_file'=>'../x.jpg']),'An edit accepted an invalid photo name');
    // The database allows any number of auctions without a photo, but never the same file twice.
    $service->updateAuction($sellerId,$id,$same+['photo_file'=>$one]);
    integrity_rejects(fn()=>$pdo->exec("UPDATE Auction SET photoFile='$one' WHERE auctionID=$plain"),'Two auctions share one photo file');
    rejects(fn()=>$service->createAuction($sellerId,auction_data($category,['photo_file'=>$one])),'A second auction was created with the same photo file');
});
run_test('the photo store keeps pictures only, under random names inside its own folder',function(){
    $dir=sys_get_temp_dir().'/auction-photo-test-'.bin2hex(random_bytes(6));
    mkdir($dir,0700);
    $file=function(string $name,string $bytes)use($dir): string { file_put_contents($dir.'/'.$name,$bytes); return $dir.'/'.$name; };
    $store=new PhotoStore($dir.'/photos'); // the folder is created with the first photo
    $gd=function_exists('imagecreatetruecolor');
    try {
        $name=$store->save($file('wide.png',png_bytes(1600,400)));
        check(PhotoStore::validName($name) && $store->path($name)===$dir.'/photos/'.$name,'A PNG was not stored under a valid name');
        [$width,$height,$type]=getimagesize($store->path($name));
        // With GD the photo is fitted inside 1200 pixels and stored as a JPEG; without GD it is stored as it arrived.
        if($gd) check($type===IMAGETYPE_JPEG && $width===1200 && $height===300 && str_ends_with($name,'.jpg'),'The photo was not resized and stored as a JPEG');
        else check($type===IMAGETYPE_PNG && $width===1600 && str_ends_with($name,'.png'),'Without GD the photo must be stored unchanged');
        check(PhotoStore::contentType($name)===($gd?'image/jpeg':'image/png'),'Wrong content type for the stored photo');
        $small=$store->save($file('small.png',png_bytes(40,30)));
        check($small!==$name && getimagesize($store->path($small))[0]===40,'A small photo was enlarged, or two photos share a name');
        // Not pictures, whatever the file is called. A GIF is a picture, but not one of the accepted kinds.
        $gif="GIF89a\x01\x00\x01\x00\x80\x00\x00\xff\xff\xff\x00\x00\x00!\xf9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;";
        foreach(['note.jpg'=>'This is text, not a picture.','script.png'=>'<?php echo 1;','empty.jpg'=>'','tiny.gif'=>$gif] as $bad=>$bytes) {
            try { $store->save($file($bad,$bytes)); }
            catch(DomainException) { continue; }
            throw new RuntimeException($bad.' was accepted as a photo');
        }
        // A file that says it holds 6000 x 6000 pixels is refused before anything tries to open it.
        $huge=png_bytes(1,1);
        try { $store->save($file('huge.png',substr($huge,0,16).pack('NN',6000,6000).substr($huge,24))); throw new RuntimeException('A 36-megapixel picture was accepted'); }
        catch(DomainException $e) { check(str_contains($e->getMessage(),'megapixels'),'Unexpected message: '.$e->getMessage()); }
        check(count(glob($dir.'/photos/*'))===2,'A rejected file was left in the photo folder');
        if($gd && function_exists('exif_read_data')) {
            // A phone stores a portrait photo sideways with the note "turn a quarter clockwise" (EXIF orientation 6).
            ob_start();imagejpeg(imagecreatetruecolor(60,20));$jpeg=ob_get_clean();
            $exif="Exif\0\0MM\0\x2A\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0";
            $turned=$store->save($file('sideways.jpg',substr($jpeg,0,2)."\xFF\xE1".pack('n',strlen($exif)+2).$exif.substr($jpeg,2)));
            check((exif_read_data($dir.'/sideways.jpg')['Orientation']??null)===6,'The test photo does not carry the orientation note');
            [$width,$height]=getimagesize($store->path($turned));
            check($width===20 && $height===60,'A sideways phone photo was not stored upright');
            check(!isset(exif_read_data($store->path($turned))['Orientation']),'The stored photo still carries metadata');
            $store->delete($turned);
        }
        // What the upload form can send.
        check($store->saveUpload(null)===null && $store->saveUpload(['error'=>UPLOAD_ERR_NO_FILE,'tmp_name'=>''])===null,'No chosen file must mean no photo');
        foreach([['error'=>UPLOAD_ERR_INI_SIZE,'tmp_name'=>''],['error'=>UPLOAD_ERR_FORM_SIZE,'tmp_name'=>''],['error'=>UPLOAD_ERR_PARTIAL,'tmp_name'=>''],
                 ['error'=>[0,0],'tmp_name'=>['a','b']],['error'=>UPLOAD_ERR_OK,'tmp_name'=>$dir.'/small.png'],'small.png'] as $entry) {
            try { $store->saveUpload($entry); }
            catch(DomainException) { continue; }
            throw new RuntimeException('Upload entry accepted: '.json_encode($entry));
        }
        check(count(glob($dir.'/photos/*'))===2,'A rejected upload was stored');
        // A name is 32 hexadecimal characters and an extension; nothing else reaches a file.
        foreach(['../wide.png','wide.png',$name.'/../'.$small,strtoupper($name),'',str_repeat('a',32).'.php',str_repeat('a',32).'.jpg'] as $bad) {
            check($store->path($bad)===null,'path() accepted '.$bad);
        }
        $store->delete('../wide.png');
        check(is_file($dir.'/wide.png'),'delete() removed a file outside the photo folder');
        $store->delete($name);$store->delete($name);$store->delete(null);
        check($store->path($name)===null && $store->path($small)!==null,'delete() did not remove exactly the named photo');
        check(PhotoStore::maxUploadBytes()>0 && PhotoStore::maxUploadBytes()<=PhotoStore::MAX_BYTES && preg_match('/^\d+(\.\d)? (MB|KB)$/',PhotoStore::maxUploadText())===1,'Upload limit is not reported');
    } finally {
        foreach(array_merge(glob($dir.'/photos/*')?:[],glob($dir.'/*.*')?:[]) as $left) @unlink($left);
        @rmdir($dir.'/photos');@rmdir($dir);
    }
});
// MySQL contention test uses independent PHP processes, avoiding inherited PDO sockets.
if ($mysql) {
    run_test('concurrent equal bids serialize: exactly one succeeds',function()use($service,$pdo,$sellerId,$buyerId,$buyer2Id,$category,$dsn,$user,$password){
        $id=$service->createAuction($sellerId,auction_data($category));
        // Hold the auction lock so independently launched bidders contend on release.
        $pdo->beginTransaction();
        $pdo->query('SELECT auctionID FROM Auction WHERE auctionID='.(int)$id.' FOR UPDATE')->fetch();
        $workers=[];
        foreach([$buyerId,$buyer2Id] as $bidder) {
            $command=[PHP_BINARY,__DIR__.'/bid_worker.php',(string)$id,(string)$bidder,'10.00'];
            $env=array_merge(getenv(),['TEST_DSN'=>$dsn,'TEST_DB_USER'=>$user,'TEST_DB_PASS'=>$password]);
            $p=proc_open($command,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$env);
            check(is_resource($p),'Could not spawn worker');fclose($pipes[0]);$workers[]=[$p,$pipes];
        }
        usleep(150000);
        $pdo->commit();
        $success=0;
        foreach($workers as [$p,$pipes]) {
            $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
            $exit=proc_close($p);check(in_array($exit,[0,3],true),'Worker failed: '.$err.$out);
            if($exit===0)$success++;
        }
        check($success===1,'Expected one accepted bid, got '.$success);
        check((int)$service->auction($id)['bid_count']===1,'Race persisted multiple equal bids');
    });
    run_test('bid rechecks expiry after waiting for the auction lock',function()use($service,$pdo,$sellerId,$buyerId,$category,$dsn,$user,$password){
        $id=$service->createAuction($sellerId,auction_data($category));
        $pdo->beginTransaction();
        $stmt=$pdo->prepare('UPDATE Auction SET endsAt=? WHERE auctionID=?');
        $stmt->execute([gmdate('Y-m-d H:i:s',time()-1),$id]);
        $env=array_merge(getenv(),['TEST_DSN'=>$dsn,'TEST_DB_USER'=>$user,'TEST_DB_PASS'=>$password]);
        $p=proc_open([PHP_BINARY,__DIR__.'/bid_worker.php',(string)$id,(string)$buyerId,'10.00'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$env);
        check(is_resource($p),'Could not spawn worker');fclose($pipes[0]);
        usleep(150000);$pdo->commit();
        $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
        check(proc_close($p)===3,'Waiting bid accepted after committed expiry: '.$out.$err);
        check((int)$service->auction($id)['bid_count']===0,'Expired bid persisted');
    });
    run_test('concurrent buy-now requests: exactly one buyer gets the item',function()use($service,$pdo,$sellerId,$buyerId,$buyer2Id,$category,$dsn,$user,$password){
        $id=$service->createAuction($sellerId,auction_data($category,['buy_now_price'=>'50.00']));
        // Hold the auction lock so that both buyers are waiting when it is released.
        $pdo->beginTransaction();
        $pdo->query('SELECT auctionID FROM Auction WHERE auctionID='.(int)$id.' FOR UPDATE')->fetch();
        $workers=[];
        foreach([$buyerId,$buyer2Id] as $buyer) {
            $env=array_merge(getenv(),['TEST_DSN'=>$dsn,'TEST_DB_USER'=>$user,'TEST_DB_PASS'=>$password]);
            $p=proc_open([PHP_BINARY,__DIR__.'/bid_worker.php',(string)$id,(string)$buyer,'buy-now'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$env);
            check(is_resource($p),'Could not spawn worker');fclose($pipes[0]);$workers[]=[$p,$pipes];
        }
        usleep(150000);
        $pdo->commit();
        $success=0;$refusals='';
        foreach($workers as [$p,$pipes]) {
            $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
            $exit=proc_close($p);check(in_array($exit,[0,3],true),'Worker failed: '.$err.$out);
            if($exit===0) $success++; else $refusals.=$out;
        }
        check($success===1,'Expected one buyer, got '.$success);
        check(str_contains($refusals,'This auction has ended.'),'The slower buyer was not told the auction had ended: '.$refusals);
        $a=$service->auction($id);
        check($a['status']==='sold' && $a['bid_count']===1 && $a['order']['bought_now']===true,'The race left the auction in a wrong state');
        $s=$pdo->prepare('SELECT COUNT(*) FROM SaleOrder WHERE auctionID=?');$s->execute([$id]);
        check((int)$s->fetchColumn()===1,'Duplicate or missing order');
        $s=$pdo->prepare("SELECT COUNT(*) FROM notifications WHERE auction_id=? AND kind='won'");$s->execute([$id]);
        check((int)$s->fetchColumn()===1,'More than one buyer was told they bought the item');
    });
    run_test('a bid racing a buy-now purchase never wins or outlives the sale',function()use($service,$pdo,$sellerId,$buyerId,$buyer2Id,$category,$dsn,$user,$password){
        $id=$service->createAuction($sellerId,auction_data($category,['buy_now_price'=>'50.00']));
        $pdo->beginTransaction();
        $pdo->query('SELECT auctionID FROM Auction WHERE auctionID='.(int)$id.' FOR UPDATE')->fetch();
        $workers=[];
        foreach([[$buyerId,'buy-now'],[$buyer2Id,'20.00']] as [$who,$amount]) {
            $env=array_merge(getenv(),['TEST_DSN'=>$dsn,'TEST_DB_USER'=>$user,'TEST_DB_PASS'=>$password]);
            $p=proc_open([PHP_BINARY,__DIR__.'/bid_worker.php',(string)$id,(string)$who,$amount],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$env);
            check(is_resource($p),'Could not spawn worker');fclose($pipes[0]);$workers[]=[$p,$pipes];
        }
        usleep(150000);
        $pdo->commit();
        $exits=[];
        foreach($workers as [$p,$pipes]) {
            $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
            $exit=proc_close($p);check(in_array($exit,[0,3],true),'Worker failed: '.$err.$out);$exits[]=$exit;
        }
        // The purchase always goes through. The bid is accepted only if it got the lock first, and then it simply loses.
        check($exits[0]===0,'The buy-now purchase was refused');
        $a=$service->auction($id);
        check($a['status']==='sold' && $a['order']['winning_cents']===5000 && $a['order']['bought_now']===true,'The purchase did not win the auction');
        check($a['bid_count']===($exits[1]===0?2:1),'Bid count does not match what the workers reported');
        check((int)$a['bids'][0]['buyer_id']===$buyerId && $a['bids'][0]['amount_cents']===5000,'The last bid stored is not the purchase');
        $s=$pdo->prepare('SELECT COUNT(*) FROM SaleOrder WHERE auctionID=?');$s->execute([$id]);
        check((int)$s->fetchColumn()===1,'Duplicate or missing order');
    });
    run_test('concurrent settlements create one outcome and one notice per recipient',function()use($service,$pdo,$sellerId,$buyerId,$category,$dsn,$user,$password){
        $service->settleDue(); // Clear any other expired fixtures first.
        $id=$service->createAuction($sellerId,auction_data($category));$service->placeBid($buyerId,$id,'20.00');
        expire($pdo,$id);
        $pdo->beginTransaction();$pdo->query('SELECT auctionID FROM Auction WHERE auctionID='.(int)$id.' FOR UPDATE')->fetch();
        $workers=[];
        for($i=0;$i<2;$i++) {
            $env=array_merge(getenv(),['TEST_DSN'=>$dsn,'TEST_DB_USER'=>$user,'TEST_DB_PASS'=>$password]);
            $p=proc_open([PHP_BINARY,__DIR__.'/settle_worker.php'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$env);
            check(is_resource($p),'Could not spawn settlement worker');fclose($pipes[0]);$workers[]=[$p,$pipes];
        }
        usleep(150000);$pdo->commit();$settled=0;
        foreach($workers as [$p,$pipes]) {
            $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
            check(proc_close($p)===0,'Settlement worker failed: '.$err.$out);$settled+=(int)trim($out);
        }
        check($settled===1,'Workers settled the same auction twice');
        $s=$pdo->prepare('SELECT COUNT(*) FROM SaleOrder WHERE auctionID=?');$s->execute([$id]);
        check((int)$s->fetchColumn()===1,'Duplicate or missing winning order');
        $s=$pdo->prepare('SELECT COUNT(*) FROM notifications WHERE auction_id=?');$s->execute([$id]);
        check((int)$s->fetchColumn()===2,'Expected exactly one notification each for winner and seller');
    });
}

echo "\n$passed passed; $failed failed (".($mysql?'MySQL':'SQLite').").\n";
exit($failed===0?0:1);
