<?php
// AI-assisted reproducible setup. Refuses to overwrite existing application data.
declare(strict_types=1);
require_once __DIR__.'/../stage2/db.php';
require_once __DIR__.'/../src/AuctionService.php';
require_once __DIR__.'/../src/PhotoStore.php';
date_default_timezone_set('UTC');
try {
    $db=connect_db();
    $driver=$db->getAttribute(PDO::ATTR_DRIVER_NAME);
    try { $db->query('SELECT userID FROM `User` LIMIT 1'); $exists=true; } catch(PDOException) {$exists=false;}
    if($exists) {fwrite(STDERR,"Application tables already exist. Setup leaves them unchanged; use a separate empty database for a fresh demo.\n");exit(1);}
    try { $db->query('SELECT id FROM users LIMIT 1'); $legacy=true; } catch(PDOException) {$legacy=false;}
    if($legacy) {fwrite(STDERR,"Legacy application tables found. Setup leaves them unchanged; migrate the SQLite database or select a separate empty database.\n");exit(1);}
    $db->exec(file_get_contents(__DIR__.'/../sql/schema.'.$driver.'.sql'));
    $insert=$db->prepare('INSERT INTO Category(name,description) VALUES(?,?)');
    foreach(['Books','Electronics','Home & Garden','Sports','Collectibles'] as $name) $insert->execute([$name,'Browse '.$name.' auctions.']);
    if(in_array('--demo',$argv,true)) {
        $service=new AuctionService($db);
        // Shared password for the four local demo accounts; the same as the Stage 1 fixtures.
        $password = 'DemoPass!2026';
        $seller=$service->register('Alex R','seller@example.test',$password,'seller');
        $buyer=$service->register('PixelFox B','buyer@example.test',$password,'buyer');
        $rival=$service->register('Taylor S','rival@example.test',$password,'buyer');
        $both=$service->register('OakAndVinyl C','both@example.test',$password,'both');
        $cats=[];foreach($service->categories() as $c) $cats[$c['name']]=$c['id'];
        // The demo items' photos are in demo-photos/. Setup stores a copy of each one the way an upload is stored.
        $photos=new PhotoStore(photo_dir());
        $photo=function(string $name) use($photos): ?string {
            $file=__DIR__.'/../demo-photos/'.$name.'.jpg';
            if(!is_file($file)) return null;
            // A photo that cannot be stored is left out; the demo data is still created.
            try { return $photos->save($file); }
            catch(Throwable $e) { fwrite(STDERR,'Photo '.$name.' left out: '.$e->getMessage()."\n"); return null; }
        };
        // $extra can replace the default item condition or bid increment for one auction, and name its photo.
        $create=function($sellerId,$title,$description,$category,$start,$reserve,$days,$extra=[]) use($service,$cats,$photo) {
            if(isset($extra['photo'])) { $extra['photo_file']=$photo($extra['photo']); unset($extra['photo']); }
            return $service->createAuction($sellerId,array_replace(['title'=>$title,'description'=>$description,'item_condition'=>'Used — good','category_id'=>$cats[$category],'starting_price'=>$start,'reserve_price'=>$reserve,'bid_increment'=>'1.00','starts_at'=>gmdate('Y-m-d H:i:s',time()-86400),'ends_at'=>gmdate('Y-m-d H:i:s',time()+$days*86400)],$extra));
        };
        $bike=$create($seller['id'],'City bicycle','A reliable everyday bicycle, recently serviced. Collection arranged with the seller.','Sports','50.00','65.00',2,['photo'=>'city-bicycle']);
        $camera=$create($seller['id'],'Compact zoom camera','A pocket-sized zoom camera with a wrist strap. The lens is clean and the shutter works.','Electronics','25.00','30.00',3,['photo'=>'compact-zoom-camera']);
        $lamp=$create($both['id'],'Brass table lamp','A table lamp with a brass base, a pleated fabric shade and a pull-chain switch.','Home & Garden','15.00','15.00',1,['photo'=>'brass-table-lamp']);
        $encyclopaedia=$create($seller['id'],'Encyclopaedia collection','Hardback reference books: encyclopaedia volumes, yearbooks, a dictionary and an atlas. Clean pages and light cover wear.','Books','12.00','15.00',4,['photo'=>'encyclopaedia-collection']);
        $ukulele=$create($both['id'],'Ukulele with padded bag','A wooden ukulele with a padded carry bag. The strings and tuners are in good order.','Collectibles','20.00','25.00',5,['photo'=>'ukulele']);
        $service->watch($buyer['id'],$bike);
        $service->watch($buyer['id'],$camera);
        $service->placeBid($buyer['id'],$bike,'50.00');
        $service->placeBid($rival['id'],$bike,'51.00');
        $service->placeBid($rival['id'],$camera,'30.00');
        $service->placeBid($buyer['id'],$lamp,'15.00');
        $expired=$create($seller['id'],'Completed demo: chaise longue','A completed example with a qualifying winning bid and a recorded order.','Home & Garden','30.00','35.00',1,['photo'=>'chaise-longue']);
        $service->placeBid($buyer['id'],$expired,'35.00');
        // The buyer also watches four finished auctions, so My Watchlist shows each outcome. This one they win.
        $service->watch($buyer['id'],$expired);
        $unsold=$create($seller['id'],'Completed demo: wristwatch','A completed example that did not attract any bids.','Collectibles','40.00','50.00',1,['photo'=>'wristwatch']);
        $stmt=$db->prepare('UPDATE Auction SET startsAt=?,endsAt=? WHERE auctionID=?');
        foreach([$expired,$unsold] as $id) $stmt->execute([gmdate('Y-m-d H:i:s',time()-172800),gmdate('Y-m-d H:i:s',time()-60),$id]);
        $service->settleDue();
        // A second Sports listing: this bidder shares a category, not an auction, with the bicycle bidders,
        // so the Recommended page shows category-based matches as well as shared-auction ones.
        $racket=$create($seller['id'],'Tennis racket','A lightly used racket with a fresh grip, a padded cover and a practice ball on a cord.','Sports','18.00','22.00',3,['buy_now_price'=>'30.00','photo'=>'tennis-racket']);
        $service->placeBid($both['id'],$racket,'18.00');

        // More running auctions: with these, every category has at least two and Browse needs a second page.
        // The racket above, the running trainers and the garden tools also have a buy-now price.
        $keyboard=$create($seller['id'],'Mechanical keyboard','A compact keyboard with white keycaps and tactile switches. All keys tested; cable included.','Electronics','35.00','45.00',6,['item_condition'=>'Used — like new','photo'=>'mechanical-keyboard']);
        $earbuds=$create($both['id'],'Wireless earbuds','In-ear wireless earbuds with their charging case and original box.','Electronics','40.00','',2,['bid_increment'=>'5.00','photo'=>'wireless-earbuds']);
        $cookbook=$create($both['id'],'Hardback cookbook','A hardback cookbook with a ribbon marker and full-page photographs. No reserve on this one.','Books','9.50','',7,['item_condition'=>'Used — like new','photo'=>'hardback-cookbook']);
        $trainers=$create($both['id'],'Running trainers, size 9','Knit trainers, worn a few times. Sold with the original box.','Sports','22.00','30.00',5,['buy_now_price'=>'38.00','photo'=>'running-trainers']);
        $boardgame=$create($seller['id'],'Strategy board game','A settlement-building game in its Chinese-language edition, with seven landmark models. All pieces counted and present.','Collectibles','14.00','20.00',4,['photo'=>'strategy-board-game']);
        $tools=$create($seller['id'],'Garden tool set','Rakes, hoes, brooms, loppers, shears, a digging fork, a spade and small hand tools, sold as one lot.','Home & Garden','28.00','35.00',6,['item_condition'=>'Used — fair','buy_now_price'=>'45.00','photo'=>'garden-tool-set']);
        $laptop=$create($seller['id'],'Laptop in original box','A laptop in its original box, still in its protective wrap, with the braided charging cable.','Electronics','150.00','',3,['item_condition'=>'New','bid_increment'=>'10.00','photo'=>'laptop-in-box']);
        // Watchers are added before the bids, so they receive the bid notifications.
        $service->watch($rival['id'],$keyboard);
        $service->watch($rival['id'],$ukulele);
        $service->watch($both['id'],$camera);
        // A bidding contest on the keyboard: four bids, two buyers, ending above the reserve.
        $service->placeBid($buyer['id'],$keyboard,'35.00');
        $service->placeBid($rival['id'],$keyboard,'37.00');
        $service->placeBid($buyer['id'],$keyboard,'40.00');
        $service->placeBid($rival['id'],$keyboard,'46.00');
        $service->placeBid($rival['id'],$earbuds,'40.00');
        // More finished examples: one sold and paid, one that ended below its reserve, one cancelled.
        $ring=$create($seller['id'],'Completed demo: silver ring','A completed example with two bidders and an order that has been paid.','Collectibles','20.00','22.00',1,['photo'=>'silver-ring']);
        $service->placeBid($both['id'],$ring,'22.00');
        $service->placeBid($rival['id'],$ring,'24.00');
        $speaker=$create($seller['id'],'Completed demo: wireless speaker','A completed example whose only bid stayed below the reserve price.','Electronics','45.00','60.00',1,['photo'=>'wireless-speaker']);
        $service->placeBid($buyer['id'],$speaker,'45.00');
        // Watched by the buyer: the ring sells to another buyer and the speaker stays below its reserve.
        $service->watch($buyer['id'],$ring);
        $service->watch($buyer['id'],$speaker);
        foreach([$ring,$speaker] as $id) $stmt->execute([gmdate('Y-m-d H:i:s',time()-172800),gmdate('Y-m-d H:i:s',time()-60),$id]);
        $service->settleDue();
        // The order for the ring is paid, and its buyer has rated the seller.
        foreach($service->orders($seller['id']) as $order) {
            if($order['auction_id']!==$ring) continue;
            $service->completeOrder($seller['id'],$order['order_id']);
            $service->rateOrder($rival['id'],$order['order_id'],4,'Well packed and posted the next day.');
        }
        $stove=$create($both['id'],'Cancelled demo: camping stove','A cancelled example: the seller withdrew it before anyone bid.','Sports','16.00','20.00',3);
        // The buyer watches it first, so the cancellation reaches them as a notification.
        $service->watch($buyer['id'],$stove);
        $service->cancelAuction($both['id'],$stove);
        echo "Demo accounts created: seller@example.test, buyer@example.test, rival@example.test, both@example.test.\nDemo password: DemoPass!2026\n";
    }
    echo "Setup complete ($driver). Start: php -S 127.0.0.1:8080 -t stage2\n";
} catch(Throwable $e) {fwrite(STDERR,'Setup failed: '.$e->getMessage()."\n");exit(1);}
