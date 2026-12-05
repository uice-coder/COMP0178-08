<?php
// AI-assisted implementation of the auction rules: accounts, listings, bids, settlement, notifications and recommendations.
declare(strict_types=1);
final class AuctionService {
    public function __construct(private PDO $db) {}
    private function all(string $sql, array $args = []): array {
        $s=$this->db->prepare($sql); $s->execute($args);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }
    private function one(string $sql, array $args = []): ?array { $r=$this->all($sql,$args); return $r[0]??null; }
    private function run(string $sql, array $args = []): int { $s=$this->db->prepare($sql); $s->execute($args); return $s->rowCount(); }
    private function now(): string { return gmdate('Y-m-d H:i:s'); }
    private function mysql(): bool { return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'; }
    private function transaction(callable $fn): mixed {
        for($attempt=0;;$attempt++) {
            try {
                if($this->mysql()) $this->db->beginTransaction(); else $this->db->exec('BEGIN IMMEDIATE');
                $result=$fn();
                if($this->mysql()) $this->db->commit(); else $this->db->exec('COMMIT');
                return $result;
            } catch(Throwable $e) {
                if($this->mysql()) { if($this->db->inTransaction()) $this->db->rollBack(); }
                else { try {$this->db->exec('ROLLBACK');} catch(Throwable) {} }
                // A deadlock or a lock timeout is tried again, twice at most, after a short pause.
                $text=$e->getMessage();
                $lockError=$e instanceof PDOException && in_array($e->getCode(),['40001','HY000'],true)
                    && (str_contains($text,'Deadlock') || str_contains($text,'locked') || str_contains($text,'Lock wait'));
                if($lockError && $attempt<2) { usleep(30000*($attempt+1)); continue; }
                throw $e;
            }
        }
    }
    public static function cents(string $value): int {
        $value=trim($value);
        if(!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D',$value)) throw new DomainException('Enter a positive price with at most two decimal places.');
        [$whole,$fraction]=array_pad(explode('.',$value,2),2,'');
        $cents=((int)$whole*100)+(int)str_pad($fraction,2,'0');
        if($cents<1 || $cents>9999999999) throw new DomainException('Price must be between £0.01 and £99,999,999.99.');
        return $cents;
    }
    private function date(string $input): string {
        $input=str_replace('T',' ',trim($input));
        if(strlen($input)===16) $input.=':00';
        $d=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$input,new DateTimeZone('UTC'));
        if(!$d || $d->format('Y-m-d H:i:s')!==$input) throw new DomainException('Enter a valid date and time (UTC).');
        return $input;
    }
    /** Convert validated integer pence to a DECIMAL value without floating point. */
    private static function decimal(int $cents): string { return intdiv($cents,100).'.'.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT); }
    /** PDO MySQL DECIMAL and SQLite fixed-decimal TEXT both return exact strings. */
    private static function storedCents(mixed $value): int { return self::cents((string)$value); }
    private function personName(string $alias): string {
        return $this->mysql()?"CONCAT($alias.firstName,' ',$alias.lastName)":"$alias.firstName || ' ' || $alias.lastName";
    }
    /** Public bidder labels retain given names and only the family-name initial. */
    private function bidderName(string $alias): string {
        return $this->mysql()
            ?"CONCAT($alias.firstName,' ',UPPER(SUBSTR($alias.lastName,1,1)))"
            :"$alias.firstName || ' ' || UPPER(SUBSTR($alias.lastName,1,1))";
    }
    private function auctionColumns(string $alias='a'): string {
        return "$alias.auctionID AS id,$alias.sellerID AS seller_id,$alias.categoryID AS category_id,$alias.title,$alias.description,
            $alias.itemCondition AS item_condition,$alias.startingPrice AS starting_cents,$alias.reservePrice AS reserve_cents,
            $alias.buyNowPrice AS buy_now_cents,$alias.photoFile AS photo_file,
            $alias.bidIncrement AS increment_cents,$alias.startsAt AS starts_at,$alias.endsAt AS ends_at,$alias.status";
    }
    public function user(int $id): ?array {
        $row=$this->one("SELECT u.userID AS id,u.firstName AS first_name,u.lastName AS last_name,u.email,u.createdAt AS created_at,
            CASE WHEN b.userID IS NOT NULL AND s.userID IS NOT NULL THEN 'both'
                 WHEN b.userID IS NOT NULL THEN 'buyer' WHEN s.userID IS NOT NULL THEN 'seller' ELSE NULL END AS role
            FROM `User` u LEFT JOIN Buyer b ON b.userID=u.userID LEFT JOIN Seller s ON s.userID=u.userID WHERE u.userID=?",[$id]);
        if($row) $row['name']=trim($row['first_name'].' '.$row['last_name']);
        return $row;
    }
    private function requireUser(int $id, ?string $role=null): array {
        $u=$this->user($id);
        if(!$u || $u['role']===null) throw new DomainException('Please sign in with a buyer or seller account.');
        if($role && !in_array($u['role'],[$role,'both'],true)) throw new DomainException('This action requires a '.$role.' account.');
        return $u;
    }
    public function register(string $name,string $email,string $password,string $role,?string $lastName=null): array {
        // Four-argument callers may still pass a full name; the registration form supplies both names explicitly.
        if($lastName===null) { $parts=preg_split('/\s+/u',trim($name),2);$firstName=$parts[0]??'';$lastName=$parts[1]??''; }
        else { $firstName=trim($name);$lastName=trim($lastName); }
        $email=strtolower(trim($email));
        foreach([$firstName,$lastName] as $part) {
            if(mb_strlen($part)<1 || mb_strlen($part)>100) throw new DomainException('First and last names must each contain 1–100 characters.');
        }
        $validEmail=strlen($email)<=255 && filter_var($email,FILTER_VALIDATE_EMAIL) && !preg_match('/[\r\n]/',$email);
        if(!$validEmail) throw new DomainException('Enter a valid email address.');
        $validPassword=strlen($password)>=12 && strlen($password)<=72 && !str_contains($password,"\0");
        if(!$validPassword) throw new DomainException('Use a password of 12–72 bytes.');
        if(!in_array($role,['buyer','seller','both'],true)) throw new DomainException('Choose buyer, seller, or both.');
        try {
            return $this->transaction(function()use($firstName,$lastName,$email,$password,$role){
                $this->run('INSERT INTO `User`(firstName,lastName,email,passwordHash,createdAt) VALUES(?,?,?,?,?)',
                    [$firstName,$lastName,$email,password_hash($password,PASSWORD_DEFAULT),$this->now()]);
                $id=(int)$this->db->lastInsertId();
                if($role==='buyer' || $role==='both') $this->run('INSERT INTO Buyer(userID) VALUES(?)',[$id]);
                if($role==='seller' || $role==='both') $this->run('INSERT INTO Seller(userID) VALUES(?)',[$id]);
                return $this->user($id);
            });
        } catch(PDOException $e) {
            if(in_array($e->getCode(),['23000','23505'],true)) throw new DomainException('An account with this email already exists.');
            throw $e;
        }
    }
    public function authenticate(string $email,string $password): array {
        $row=$this->one('SELECT userID,passwordHash FROM `User` WHERE email=?',[strtolower(trim($email))]);
        // A fixed valid dummy hash keeps a missing-account failure on the password path.
        $hash=$row['passwordHash']??'$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
        if(!password_verify($password,$hash) || !$row) throw new DomainException('Email or password is incorrect.');
        return $this->requireUser((int)$row['userID']);
    }
    public function categories(): array { return $this->all('SELECT categoryID AS id,name,description FROM Category ORDER BY name'); }
    /** The query behind every auction list: each auction with its seller, category, current price, bid count and leading bidder. */
    private function baseSql(string $moreColumns=''): string {
        // The highest bid of an auction: the largest amount first, and the earlier bid if two amounts were equal.
        $top='FROM Bid b WHERE b.auctionID=a.auctionID ORDER BY CAST(b.amount AS DECIMAL(10,2)) DESC,b.bidID ASC LIMIT 1';
        return "SELECT ".$this->auctionColumns().", ".$this->personName('u')." AS seller_name,c.name AS category_name,
            COALESCE((SELECT b.amount $top),a.startingPrice) AS current_cents,
            (SELECT COUNT(*) FROM Bid b WHERE b.auctionID=a.auctionID) AS bid_count,
            (SELECT b.buyerID $top) AS leading_buyer_id$moreColumns
            FROM Auction a JOIN Seller s ON s.userID=a.sellerID JOIN `User` u ON u.userID=s.userID JOIN Category c ON c.categoryID=a.categoryID";
    }
    private function enrich(array $a): array {
        foreach(['id','seller_id','category_id','bid_count'] as $k) $a[$k]=(int)$a[$k];
        foreach(['starting_cents','increment_cents','current_cents'] as $k) $a[$k]=self::storedCents($a[$k]);
        foreach(['reserve_cents','buy_now_cents'] as $k) $a[$k]=$a[$k]===null?null:self::storedCents($a[$k]);
        $a['leading_buyer_id']=$a['leading_buyer_id']===null?null:(int)$a['leading_buyer_id'];
        $a['min_bid_cents']=$a['bid_count']?$a['current_cents']+$a['increment_cents']:$a['starting_cents'];
        return $a;
    }
    public function browse(array $filters=[]): array {
        $where=[];$args=[];
        if(($q=trim((string)($filters['q']??'')))!=='') {
            // Bind complete LIKE patterns and escape wildcard input as a literal search.
            $q=str_replace(['!','%','_'],['!!','!%','!_'],$q);
            $where[]="(a.title LIKE ? ESCAPE '!' OR a.description LIKE ? ESCAPE '!')"; $args[]='%'.$q.'%';$args[]='%'.$q.'%';
        }
        if(!empty($filters['category'])) {$where[]='a.categoryID=?';$args[]=(int)$filters['category'];}
        $status=$filters['status']??'open';
        if(in_array($status,['open','sold','unsold','cancelled'],true)) {$where[]='a.status=?';$args[]=$status;}
        $sorts=[
            'ending'=>'a.endsAt ASC,a.auctionID ASC',
            'price_asc'=>'CAST(current_cents AS DECIMAL(10,2)) ASC,a.auctionID ASC',
            'price_desc'=>'CAST(current_cents AS DECIMAL(10,2)) DESC,a.auctionID ASC',
            'newest'=>'a.auctionID DESC',
        ];
        $sort=$sorts[$filters['sort']??'ending']??$sorts['ending'];
        return array_map($this->enrich(...),$this->all($this->baseSql().($where?' WHERE '.implode(' AND ',$where):'').' ORDER BY '.$sort,$args));
    }
    public function auction(int $id,?int $viewerId=null): array {
        // Read the summary, history and outcome from one consistent snapshot.
        return $this->transaction(function()use($id,$viewerId){
            $a=$this->one($this->baseSql().' WHERE a.auctionID=?',[$id]);
            if(!$a) throw new DomainException('Auction not found.');
            $a=$this->enrich($a);
            $a['bids']=$this->all('SELECT b.bidID AS id,b.buyerID AS buyer_id,'.$this->bidderName('u').' AS buyer_name,
                    b.amount AS amount_cents,b.placedAt AS created_at
                FROM Bid b JOIN Buyer r ON r.userID=b.buyerID JOIN `User` u ON u.userID=r.userID
                WHERE b.auctionID=? ORDER BY b.placedAt DESC,b.bidID DESC',[$id]);
            foreach($a['bids'] as &$bid) $bid['amount_cents']=self::storedCents($bid['amount_cents']);unset($bid);
            $a['watching']=$viewerId!==null
                && $this->one('SELECT buyerID AS buyer_id FROM WatchlistEntry WHERE buyerID=? AND auctionID=?',[$viewerId,$id])!==null;
            $a['order']=$this->one('SELECT o.orderID AS id,o.status,o.createdAt AS created_at,'.$this->bidderName('u').' AS winner_name,
                    b.amount AS winning_cents
                FROM SaleOrder o JOIN Bid b ON b.auctionID=o.auctionID AND b.bidID=o.winningBidID JOIN `User` u ON u.userID=b.buyerID
                WHERE o.auctionID=?',[$id]);
            if($a['order']) {
                $a['order']['winning_cents']=self::storedCents($a['order']['winning_cents']);
                // Ordinary bids stay below the buy-now price, so a winning bid at that price is a buy-now purchase.
                $a['order']['bought_now']=$a['order']['winning_cents']===$a['buy_now_cents'];
            }
            $a['seller_rating']=$this->sellerRating($a['seller_id']);
            return $a;
        });
    }
    /** Checks the descriptive details of a listing and returns [title, description, condition or null, category ID]. */
    // The optional photo arrives as the file name PhotoStore gave it; anything else is refused.
    private function photoFile(mixed $name): ?string {
        if($name===null || $name==='') return null;
        if(!is_string($name) || !preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/',$name)) throw new DomainException('Invalid photo file.');
        return $name;
    }
    private function listingDetails(array $input): array {
        $title=trim((string)($input['title']??'')); $description=trim((string)($input['description']??''));
        if(mb_strlen($title)<3 || mb_strlen($title)>200) throw new DomainException('Title must contain 3–200 characters.');
        if(mb_strlen($description)<10 || mb_strlen($description)>10000) throw new DomainException('Description must contain 10–10,000 characters.');
        $condition=trim((string)($input['item_condition']??''));
        if(mb_strlen($condition)>100) throw new DomainException('Item condition must contain at most 100 characters.');
        $category=(int)($input['category_id']??0);
        if(!$this->one('SELECT categoryID FROM Category WHERE categoryID=?',[$category])) throw new DomainException('Choose an existing category.');
        return [$title,$description,$condition===''?null:$condition,$category];
    }
    public function createAuction(int $userId,array $input): int {
        $this->requireUser($userId,'seller');
        [$title,$description,$condition,$category]=$this->listingDetails($input);
        $starting=self::cents((string)($input['starting_price']??''));
        $reserveInput=trim((string)($input['reserve_price']??''));
        $reserve=$reserveInput===''?null:self::cents($reserveInput);
        $increment=self::cents((string)($input['bid_increment']??'1.00'));
        if($reserve!==null && $reserve<$starting) throw new DomainException('Reserve must be at least the starting price.');
        $buyNowInput=trim((string)($input['buy_now_price']??''));
        $buyNow=$buyNowInput===''?null:self::cents($buyNowInput);
        if($buyNow!==null && $buyNow<=$starting) throw new DomainException('Buy-now price must be higher than the starting price.');
        if($buyNow!==null && $reserve!==null && $buyNow<$reserve) throw new DomainException('Buy-now price must be at least the reserve price.');
        $start=empty($input['starts_at'])?$this->now():$this->date((string)$input['starts_at']);
        $end=$this->date((string)($input['ends_at']??''));
        if($end<=$this->now() || $end<=$start) throw new DomainException('End time must be in the future and after the start.');
        $photo=$this->photoFile($input['photo_file']??null);
        $this->run('INSERT INTO Auction(sellerID,categoryID,title,description,itemCondition,
                startingPrice,reservePrice,buyNowPrice,photoFile,bidIncrement,startsAt,endsAt,status)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$userId,$category,$title,$description,$condition,self::decimal($starting),$reserve===null?null:self::decimal($reserve),
             $buyNow===null?null:self::decimal($buyNow),$photo,self::decimal($increment),$start,$end,'open']);
        return (int)$this->db->lastInsertId();
    }
    private function lockedAuction(int $id): array {
        $a=$this->one('SELECT '.$this->auctionColumns().' FROM Auction a WHERE a.auctionID=?'.($this->mysql()?' FOR UPDATE':''),[$id]);
        if(!$a) throw new DomainException('Auction not found.');
        foreach(['starting_cents','increment_cents'] as $key) $a[$key]=self::storedCents($a[$key]);
        foreach(['reserve_cents','buy_now_cents'] as $key) $a[$key]=$a[$key]===null?null:self::storedCents($a[$key]);
        return $a;
    }
    private function topBid(int $id): ?array {
        $bid=$this->one('SELECT bidID AS id,auctionID AS auction_id,buyerID AS buyer_id,amount AS amount_cents,placedAt AS created_at
            FROM Bid WHERE auctionID=? ORDER BY CAST(amount AS DECIMAL(10,2)) DESC,bidID ASC LIMIT 1',[$id]);
        if($bid) $bid['amount_cents']=self::storedCents($bid['amount_cents']);
        return $bid;
    }
    private function notify(int $userId,int $auctionId,string $kind,string $message): void {
        $user=$this->requireUser($userId);
        $now=$this->now();
        $this->run('INSERT INTO notifications(user_id,auction_id,kind,message,created_at) VALUES(?,?,?,?,?)',
            [$userId,$auctionId,$kind,$message,$now]);
        $notification=(int)$this->db->lastInsertId();
        $this->run('INSERT INTO email_outbox(notification_id,recipient,subject,body,status,attempts,created_at) VALUES(?,?,?,?,?,?,?)',
            [$notification,$user['email'],'Auction-it: '.str_replace('_',' ',$kind),$message.' (Auction #'.$auctionId.')','queued',0,$now]);
    }
    /** The buyers watching an auction, lowest user ID first. */
    private function watcherIds(int $auctionId): array {
        $rows=$this->all('SELECT buyerID AS buyer_id FROM WatchlistEntry WHERE auctionID=? ORDER BY buyerID',[$auctionId]);
        return array_map(fn($w)=>(int)$w['buyer_id'],$rows);
    }
    public function placeBid(int $userId,int $auctionId,string $amount): int {
        $this->requireUser($userId,'buyer'); $cents=self::cents($amount);
        return $this->transaction(function()use($userId,$auctionId,$cents){
            $a=$this->lockedAuction($auctionId);$now=$this->now();
            if((int)$a['seller_id']===$userId) throw new DomainException('You cannot bid on your own auction.');
            if($a['status']!=='open' || $a['ends_at']<=$now) throw new DomainException('This auction has ended.');
            if($a['starts_at']>$now) throw new DomainException('This auction has not started yet.');
            $top=$this->topBid($auctionId);
            $min=$top?(int)$top['amount_cents']+(int)$a['increment_cents']:(int)$a['starting_cents'];
            // Ordinary bids stay below the buy-now price. Once the lowest allowed bid would reach it, only Buy now is left.
            if($a['buy_now_cents']!==null && max($cents,$min)>=$a['buy_now_cents']) {
                $price=number_format($a['buy_now_cents']/100,2,'.','');
                throw new DomainException('Bids must stay below the buy-now price of £'.$price.'. Use Buy now to buy this item at that price.');
            }
            if($cents<$min) throw new DomainException('Bid at least £'.number_format($min/100,2,'.','').'.');
            $this->run('INSERT INTO Bid(auctionID,buyerID,amount,placedAt) VALUES(?,?,?,?)',[$auctionId,$userId,self::decimal($cents),$now]);
            $bidId=(int)$this->db->lastInsertId();
            $notified=[];$amount=number_format($cents/100,2,'.','');
            if($top && (int)$top['buyer_id']!==$userId) {
                $this->notify((int)$top['buyer_id'],$auctionId,'outbid','You were outbid on '.$a['title'].'. The highest bid is now £'.$amount.'.');
                $notified[]=(int)$top['buyer_id'];
            }
            // Watchers hear about the bid too, except the bidder and the buyer who was just told they were outbid.
            foreach($this->watcherIds($auctionId) as $uid) {
                if($uid===$userId || in_array($uid,$notified,true)) continue;
                $this->notify($uid,$auctionId,'watched_bid','A new bid of £'.$amount.' was placed on '.$a['title'].'.');
            }
            return $bidId;
        });
    }
    public function watch(int $userId,int $auctionId,bool $watch=true): void {
        $this->requireUser($userId,'buyer');
        $this->transaction(function()use($userId,$auctionId,$watch){
            $a=$this->lockedAuction($auctionId);
            if($watch) {
                if((int)$a['seller_id']===$userId) throw new DomainException('Your own auctions are already under My Listings.');
                $watching=$this->one('SELECT buyerID AS buyer_id FROM WatchlistEntry WHERE buyerID=? AND auctionID=?',[$userId,$auctionId]);
                if(!$watching) $this->run('INSERT INTO WatchlistEntry(buyerID,auctionID,watchedAt) VALUES(?,?,?)',[$userId,$auctionId,$this->now()]);
            } else $this->run('DELETE FROM WatchlistEntry WHERE buyerID=? AND auctionID=?',[$userId,$auctionId]);
        });
    }
    /** The seller corrects the title, description, condition or category. Allowed under the same rule as cancelling: open, not ended, no bids yet. */
    // The photo changes only when $input has the key photo_file: a file name replaces it and null removes it.
    // Returns the file name of a photo that is no longer used, so that the caller can delete the file.
    public function updateAuction(int $userId,int $auctionId,array $input): ?string {
        $this->requireUser($userId,'seller');
        [$title,$description,$condition,$category]=$this->listingDetails($input);
        $photoGiven=array_key_exists('photo_file',$input);
        $newPhoto=$photoGiven?$this->photoFile($input['photo_file']):null;
        return $this->transaction(function()use($userId,$auctionId,$title,$description,$condition,$category,$photoGiven,$newPhoto){
            $a=$this->lockedAuction($auctionId);
            if((int)$a['seller_id']!==$userId) throw new DomainException('Only the seller can edit this auction.');
            $editable=$a['status']==='open' && $a['ends_at']>$this->now() && !$this->topBid($auctionId);
            if(!$editable) throw new DomainException('Only an unbid, unexpired open auction can be edited.');
            $photo=$photoGiven?$newPhoto:$a['photo_file'];
            // Saving the form without a change writes nothing and notifies nobody.
            $unchanged=$title===$a['title'] && $description===$a['description']
                && $condition===$a['item_condition'] && $category===(int)$a['category_id'] && $photo===$a['photo_file'];
            if($unchanged) return null;
            $this->run('UPDATE Auction SET title=?,description=?,itemCondition=?,categoryID=?,photoFile=? WHERE auctionID=?',
                [$title,$description,$condition,$category,$photo,$auctionId]);
            foreach($this->watcherIds($auctionId) as $uid) $this->notify($uid,$auctionId,'updated',$title.' was updated by its seller.');
            return $photo===$a['photo_file']?null:$a['photo_file'];
        });
    }
    public function cancelAuction(int $userId,int $auctionId): void {
        $this->requireUser($userId,'seller');
        $this->transaction(function()use($userId,$auctionId){
            $a=$this->lockedAuction($auctionId);
            if((int)$a['seller_id']!==$userId) throw new DomainException('Only the seller can cancel this auction.');
            $cancellable=$a['status']==='open' && $a['ends_at']>$this->now() && !$this->topBid($auctionId);
            if(!$cancellable) throw new DomainException('Only an unbid, unexpired open auction can be cancelled.');
            $this->run("UPDATE Auction SET status='cancelled' WHERE auctionID=?",[$auctionId]);
            foreach($this->watcherIds($auctionId) as $uid) $this->notify($uid,$auctionId,'cancelled',$a['title'].' was cancelled by its seller.');
        });
    }
    public function settleDue(): int {
        $ids=$this->all("SELECT auctionID AS id FROM Auction WHERE status='open' AND endsAt<=? ORDER BY auctionID",[$this->now()]); $count=0;
        foreach($ids as $id) {
            $count+=(int)$this->transaction(function()use($id){
                $a=$this->lockedAuction((int)$id['id']);
                if($a['status']!=='open' || $a['ends_at']>$this->now()) return 0;
                $top=$this->topBid((int)$a['id']);
                $sold=$top && ($a['reserve_cents']===null || (int)$top['amount_cents']>=(int)$a['reserve_cents']);
                $this->run('UPDATE Auction SET status=? WHERE auctionID=?',[$sold?'sold':'unsold',$a['id']]);
                if($sold) {
                    $this->run("INSERT INTO SaleOrder(auctionID,winningBidID,status,createdAt) VALUES(?,?,'awaiting_payment',?)",
                        [$a['id'],$top['id'],$this->now()]);
                }
                $this->announceOutcome($a,$sold?$top:null);
                return 1;
            });
        }
        return $count;
    }
    /** Tells the seller, the winner, every bidder and every watcher how an auction ended, each of them once. */
    private function announceOutcome(array $a,?array $winningBid,bool $boughtNow=false): void {
        $people=[(int)$a['seller_id']=>true];
        if($winningBid) $people[(int)$winningBid['buyer_id']]=true;
        $involved=$this->all('SELECT DISTINCT buyerID AS buyer_id FROM Bid WHERE auctionID=?
            UNION SELECT buyerID AS buyer_id FROM WatchlistEntry WHERE auctionID=?',[$a['id'],$a['id']]);
        foreach($involved as $r) $people[(int)$r['buyer_id']]=true;
        ksort($people);
        $result=' ended without a qualifying winning bid.';
        if($winningBid) $result=' sold for £'.number_format((int)$winningBid['amount_cents']/100,2,'.','').($boughtNow?' with Buy now.':'.');
        foreach(array_keys($people) as $uid) {
            $outcome=$winningBid?'sold':'unsold';
            $message=$a['title'].$result;
            if($winningBid && $uid===(int)$winningBid['buyer_id']) { $outcome='won';$message=($boughtNow?'You bought it! ':'You won! ').$message; }
            elseif($uid===(int)$a['seller_id']) $message='Your auction '.$message;
            $this->notify($uid,(int)$a['id'],$outcome,$message);
        }
    }
    /**
     * A buyer pays the seller's buy-now price. The purchase is stored as the winning bid, and the auction is sold
     * and its order created in the same transaction, so only one buyer can get the item. Returns the order ID.
     */
    public function buyNow(int $userId,int $auctionId): int {
        $this->requireUser($userId,'buyer');
        return $this->transaction(function()use($userId,$auctionId){
            // The auction row stays locked until the sale is written: a second buyer, or a bid, waits and then finds it sold.
            $a=$this->lockedAuction($auctionId);$now=$this->now();
            if((int)$a['seller_id']===$userId) throw new DomainException('You cannot buy your own item.');
            if($a['status']!=='open' || $a['ends_at']<=$now) throw new DomainException('This auction has ended.');
            if($a['starts_at']>$now) throw new DomainException('This auction has not started yet.');
            if($a['buy_now_cents']===null) throw new DomainException('This auction has no buy-now price.');
            // Every ordinary bid is below the buy-now price, so this bid is the highest.
            $this->run('INSERT INTO Bid(auctionID,buyerID,amount,placedAt) VALUES(?,?,?,?)',
                [$auctionId,$userId,self::decimal($a['buy_now_cents']),$now]);
            $bidId=(int)$this->db->lastInsertId();
            // The auction ends now, not at its planned end time. The end must stay after the start,
            // so an auction bought in the second it started ends one second after its start.
            $endedAt=$now>$a['starts_at']?$now:gmdate('Y-m-d H:i:s',strtotime($a['starts_at'].' UTC')+1);
            $this->run("UPDATE Auction SET status='sold',endsAt=? WHERE auctionID=?",[$endedAt,$auctionId]);
            $this->run("INSERT INTO SaleOrder(auctionID,winningBidID,status,createdAt) VALUES(?,?,'awaiting_payment',?)",[$auctionId,$bidId,$now]);
            $orderId=(int)$this->db->lastInsertId();
            $this->announceOutcome($a,['buyer_id'=>$userId,'amount_cents'=>$a['buy_now_cents']],true);
            return $orderId;
        });
    }
    public function notifications(int $userId): array {
        $this->requireUser($userId);
        return $this->all('SELECT * FROM notifications WHERE user_id=? ORDER BY id DESC',[$userId]);
    }
    /** How many of this user's notifications are unread. The navigation bar shows this number on every page. */
    public function unreadCount(int $userId): int {
        return (int)$this->one('SELECT COUNT(*) AS unread FROM notifications WHERE user_id=? AND read_at IS NULL',[$userId])['unread'];
    }
    public function markRead(int $userId): void {
        $this->requireUser($userId);
        $this->run('UPDATE notifications SET read_at=? WHERE user_id=? AND read_at IS NULL',[$this->now(),$userId]);
    }
    public function emails(int $userId): array {
        $this->requireUser($userId);
        return $this->all('SELECT e.id,e.subject,e.body,e.status,e.attempts,e.created_at,e.sent_at
            FROM email_outbox e JOIN notifications n ON n.id=e.notification_id WHERE n.user_id=? ORDER BY e.id DESC',[$userId]);
    }
    public function recommendations(int $userId): array {
        // Collaborative filtering in one query ("the sorts of things similar buyers are currently bidding on").
        // peer: every other buyer who has bid in a category this buyer has bid in. Similarity is
        //       1 per shared category plus 2 more per auction that both buyers bid on.
        // Candidates are the auctions those peers have bid on that are still running, are not this
        // user's own listings and have no bid from this user. Score = sum of the peers' similarity.
        $this->requireUser($userId);$now=$this->now();
        $ranked=$this->all("SELECT a.auctionID AS auction_id,SUM(peer.similarity) AS score
            FROM (
                SELECT theirs.buyerID AS buyer_id,
                    COUNT(DISTINCT theirAuction.categoryID)
                    + 2*COUNT(DISTINCT CASE WHEN theirs.auctionID=mine.auctionID THEN theirs.auctionID END) AS similarity
                FROM Bid mine
                JOIN Auction myAuction ON myAuction.auctionID=mine.auctionID
                JOIN Auction theirAuction ON theirAuction.categoryID=myAuction.categoryID
                JOIN Bid theirs ON theirs.auctionID=theirAuction.auctionID
                WHERE mine.buyerID=? AND theirs.buyerID<>?
                GROUP BY theirs.buyerID
            ) peer
            JOIN (SELECT DISTINCT buyerID,auctionID FROM Bid) peerBid ON peerBid.buyerID=peer.buyer_id
            JOIN Auction a ON a.auctionID=peerBid.auctionID
            WHERE a.status='open' AND a.startsAt<=? AND a.endsAt>? AND a.sellerID<>?
                AND NOT EXISTS (SELECT 1 FROM Bid already WHERE already.auctionID=a.auctionID AND already.buyerID=?)
            GROUP BY a.auctionID,a.endsAt
            ORDER BY score DESC,a.endsAt ASC,a.auctionID ASC
            LIMIT 6",[$userId,$userId,$now,$now,$userId,$userId]);
        if(!$ranked) return [];
        // Load the display details (current price, bid count, seller) for the ranked auctions.
        $ids=array_map(fn($r)=>(int)$r['auction_id'],$ranked);
        $details=[];
        $marks=implode(',',array_fill(0,count($ids),'?'));
        foreach($this->all($this->baseSql().' WHERE a.auctionID IN ('.$marks.')',$ids) as $row) {
            $row=$this->enrich($row);$details[$row['id']]=$row;
        }
        $rows=[];
        foreach($ranked as $r) { $a=$details[(int)$r['auction_id']];$a['score']=(int)$r['score'];$rows[]=$a; }
        return $rows;
    }
    /**
     * Order for the buyer's lists: running auctions first, the soonest to end at the top; then finished ones, most recent first.
     * The rows must arrive ordered by end time.
     */
    private function runningFirst(array $rows,string $now): array {
        $running=[];$ended=[];
        foreach($rows as $r) { if($r['status']==='open' && $r['ends_at']>$now) $running[]=$r; else $ended[]=$r; }
        return array_merge($running,array_reverse($ended));
    }
    /** One row per auction this buyer has bid on: their highest bid, the current highest bid and how they stand. */
    public function bidStandings(int $userId): array {
        $this->requireUser($userId,'buyer');$now=$this->now();
        // mine: the auctions this buyer has bid on, with how many bids they placed on each.
        // The three subqueries read the buyer's highest bid, the overall highest bid and who placed it.
        // won: the bid recorded on the order, present only when the auction was sold.
        $top='ORDER BY CAST(b.amount AS DECIMAL(10,2)) DESC,b.bidID ASC LIMIT 1';
        $rows=$this->all("SELECT a.auctionID AS id,a.title,a.endsAt AS ends_at,a.status,a.bidIncrement AS increment_cents,mine.your_bid_count,
                (SELECT b.amount FROM Bid b WHERE b.auctionID=a.auctionID AND b.buyerID=mine.buyerID $top) AS your_max_cents,
                (SELECT b.amount FROM Bid b WHERE b.auctionID=a.auctionID $top) AS current_cents,
                (SELECT b.buyerID FROM Bid b WHERE b.auctionID=a.auctionID $top) AS leading_buyer_id,
                won.buyerID AS winner_id
            FROM (SELECT auctionID,buyerID,COUNT(*) AS your_bid_count FROM Bid WHERE buyerID=? GROUP BY auctionID,buyerID) mine
            JOIN Auction a ON a.auctionID=mine.auctionID
            LEFT JOIN SaleOrder o ON o.auctionID=a.auctionID
            LEFT JOIN Bid won ON won.auctionID=o.auctionID AND won.bidID=o.winningBidID
            ORDER BY a.endsAt ASC,a.auctionID ASC",[$userId]);
        foreach($rows as &$r) {
            foreach(['id','your_bid_count','leading_buyer_id'] as $k) $r[$k]=(int)$r[$k];
            foreach(['increment_cents','your_max_cents','current_cents'] as $k) $r[$k]=self::storedCents($r[$k]);
            $r['winner_id']=$r['winner_id']===null?null:(int)$r['winner_id'];
            $r['min_bid_cents']=$r['current_cents']+$r['increment_cents'];
            $r['running']=$r['status']==='open' && $r['ends_at']>$now;
            $r['standing']=match(true) {
                $r['running'] => $r['leading_buyer_id']===$userId?'winning':'outbid',
                $r['status']==='sold' => $r['winner_id']===$userId?'won':'lost',
                $r['status']==='open' => 'closing', // past its end time, not settled yet
                default => $r['status'], // 'unsold': the highest bid was below the reserve
            };
        }
        unset($r);
        return $this->runningFirst($rows,$now);
    }
    /** The auctions on this buyer's watchlist, with the same price and bid details as the browse list, and the outcome of each. */
    public function watchlist(int $userId): array {
        $this->requireUser($userId,'buyer');$now=$this->now();
        // winner_id: the buyer whose bid is recorded on the order, present only when the auction was sold.
        $winner=',(SELECT won.buyerID FROM SaleOrder o JOIN Bid won ON won.auctionID=o.auctionID AND won.bidID=o.winningBidID
            WHERE o.auctionID=a.auctionID) AS winner_id';
        // Joining the buyer's watchlist rows to the auctions reads only the watched auctions.
        $rows=$this->all($this->baseSql($winner).' JOIN WatchlistEntry w ON w.auctionID=a.auctionID
            WHERE w.buyerID=? ORDER BY a.endsAt ASC,a.auctionID ASC',[$userId]);
        foreach($rows as &$r) {
            $r=$this->enrich($r);
            $r['winner_id']=$r['winner_id']===null?null:(int)$r['winner_id'];
            $r['outcome']=match(true) {
                $r['status']==='open' && $r['ends_at']>$now => 'running',
                $r['status']==='open' => 'closing', // past its end time, not settled yet
                $r['status']==='sold' => $r['winner_id']===$userId?'won':'sold',
                default => $r['status'], // 'unsold' or 'cancelled'
            };
        }
        unset($r);
        return $this->runningFirst($rows,$now);
    }
    /** The orders this user is part of, as the winning buyer ('bought') or as the seller ('sold'), newest first. */
    public function orders(int $userId): array {
        $this->requireUser($userId);
        // The winning bid links the order to its buyer; the auction links it to its seller.
        // Only the two people in a sale see each other's full name and email.
        $rows=$this->all('SELECT o.orderID AS order_id,o.auctionID AS auction_id,o.status AS order_status,o.createdAt AS created_at,
                o.completedAt AS completed_at,r.stars AS rating_stars,r.comment AS rating_comment,a.title,b.amount AS winning_cents,
                a.sellerID AS seller_id,'.$this->personName('su').' AS seller_name,su.email AS seller_email,
                b.buyerID AS buyer_id,'.$this->personName('bu').' AS buyer_name,bu.email AS buyer_email
            FROM SaleOrder o
            JOIN Auction a ON a.auctionID=o.auctionID
            JOIN Bid b ON b.auctionID=o.auctionID AND b.bidID=o.winningBidID
            JOIN `User` su ON su.userID=a.sellerID
            JOIN `User` bu ON bu.userID=b.buyerID
            LEFT JOIN Rating r ON r.orderID=o.orderID
            WHERE b.buyerID=? OR a.sellerID=?
            ORDER BY o.orderID DESC',[$userId,$userId]);
        $orders=[];
        foreach($rows as $r) {
            $bought=(int)$r['buyer_id']===$userId;
            $orders[]=['order_id'=>(int)$r['order_id'],'auction_id'=>(int)$r['auction_id'],'title'=>$r['title'],
                'order_status'=>$r['order_status'],'created_at'=>$r['created_at'],'completed_at'=>$r['completed_at'],
                'rating_stars'=>$r['rating_stars']===null?null:(int)$r['rating_stars'],'rating_comment'=>$r['rating_comment'],
                'winning_cents'=>self::storedCents($r['winning_cents']),'role'=>$bought?'bought':'sold',
                'other_name'=>$bought?$r['seller_name']:$r['buyer_name'],'other_email'=>$bought?$r['seller_email']:$r['buyer_email']];
        }
        return $orders;
    }
    /** The seller confirms that the buyer has paid: the order moves from awaiting_payment to completed, once, and the time is recorded. */
    public function completeOrder(int $userId,int $orderId): void {
        $this->requireUser($userId,'seller');
        $this->transaction(function()use($userId,$orderId){
            $o=$this->one('SELECT o.auctionID AS auction_id,a.sellerID AS seller_id,a.title,b.buyerID AS buyer_id,b.amount AS winning_cents
                FROM SaleOrder o JOIN Auction a ON a.auctionID=o.auctionID JOIN Bid b ON b.auctionID=o.auctionID AND b.bidID=o.winningBidID
                WHERE o.orderID=?',[$orderId]);
            // Another seller's order gets the same answer as a missing one.
            if(!$o || (int)$o['seller_id']!==$userId) throw new DomainException('Order not found.');
            // The status test is part of the UPDATE, so two requests at once cannot both complete the order.
            $completed=$this->run("UPDATE SaleOrder SET status='completed',completedAt=? WHERE orderID=? AND status='awaiting_payment'",
                [$this->now(),$orderId]);
            if($completed!==1) throw new DomainException('This order is already completed.');
            $paid=number_format(self::storedCents($o['winning_cents'])/100,2,'.','');
            $this->notify((int)$o['buyer_id'],(int)$o['auction_id'],'order_completed',
                'The seller confirmed your payment of £'.$paid.' for '.$o['title'].'. Your order is complete.');
        });
    }
    /** The buyer of a completed order rates its seller from 1 to 5 stars, once, with an optional comment. */
    public function rateOrder(int $userId,int $orderId,int $stars,string $comment=''): void {
        $this->requireUser($userId,'buyer');
        if($stars<1 || $stars>5) throw new DomainException('Choose a rating from 1 to 5 stars.');
        $comment=trim($comment);
        if(mb_strlen($comment)>500) throw new DomainException('The comment must contain at most 500 characters.');
        $this->transaction(function()use($userId,$orderId,$stars,$comment){
            $o=$this->one('SELECT o.status,o.auctionID AS auction_id,a.sellerID AS seller_id,a.title,b.buyerID AS buyer_id
                FROM SaleOrder o JOIN Auction a ON a.auctionID=o.auctionID JOIN Bid b ON b.auctionID=o.auctionID AND b.bidID=o.winningBidID
                WHERE o.orderID=?',[$orderId]);
            // Another buyer's order gets the same answer as a missing one.
            if(!$o || (int)$o['buyer_id']!==$userId) throw new DomainException('Order not found.');
            if($o['status']!=='completed') throw new DomainException('You can rate the seller once the order is completed.');
            // The order is the primary key of Rating, so two requests at once cannot both store a rating.
            try {
                $this->run('INSERT INTO Rating(orderID,stars,comment,createdAt) VALUES(?,?,?,?)',
                    [$orderId,$stars,$comment===''?null:$comment,$this->now()]);
            } catch(PDOException $e) {
                if(str_starts_with((string)$e->getCode(),'23')) throw new DomainException('You have already rated this order.');
                throw $e;
            }
            $this->notify((int)$o['seller_id'],(int)$o['auction_id'],'rated','The buyer of '.$o['title'].' rated you '.$stars.' out of 5.');
        });
    }
    /** How buyers have rated a seller: the number of ratings and their average to one decimal place (null when there are none). */
    public function sellerRating(int $sellerId): array {
        // A rating belongs to an order, and the order's auction names the seller.
        $row=$this->one('SELECT COUNT(*) AS rating_count,AVG(r.stars) AS average
            FROM Rating r JOIN SaleOrder o ON o.orderID=r.orderID JOIN Auction a ON a.auctionID=o.auctionID
            WHERE a.sellerID=?',[$sellerId]);
        $count=(int)$row['rating_count'];
        return ['count'=>$count,'average'=>$count?round((float)$row['average'],1):null];
    }
}
