<?php
// AI-assisted reproducible setup. Refuses to overwrite existing application data.
declare(strict_types=1);
require_once __DIR__.'/../stage2/db.php';
require_once __DIR__.'/../src/AuctionService.php';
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
        // $extra can replace the default item condition or bid increment for one auction.
        $create=function($sellerId,$title,$description,$category,$start,$reserve,$days,$extra=[]) use($service,$cats) {
            return $service->createAuction($sellerId,array_replace(['title'=>$title,'description'=>$description,'item_condition'=>'Used — good','category_id'=>$cats[$category],'starting_price'=>$start,'reserve_price'=>$reserve,'bid_increment'=>'1.00','starts_at'=>gmdate('Y-m-d H:i:s',time()-86400),'ends_at'=>gmdate('Y-m-d H:i:s',time()+$days*86400)],$extra));
        };
        $bike=$create($seller['id'],'City bicycle','A reliable everyday bicycle, recently serviced. Collection arranged with the seller.','Sports','50.00','65.00',2);
        $camera=$create($seller['id'],'Compact film camera','A classic compact camera with working shutter and a clean lens. Film not included.','Electronics','25.00','30.00',3);
        $lamp=$create($both['id'],'Oak desk lamp','A warm desk lamp in solid oak, perfect for a reading corner.','Home & Garden','15.00','15.00',1);
        $books=$create($seller['id'],'Database book collection','Three introductory database books, with clean pages and light cover wear.','Books','12.00','15.00',4);
        $vinyl=$create($both['id'],'Jazz vinyl collection','Five carefully stored records with original sleeves. See description for condition.','Collectibles','20.00','25.00',5);
        $service->watch($buyer['id'],$bike);
        $service->watch($buyer['id'],$camera);
        $service->placeBid($buyer['id'],$bike,'50.00');
        $service->placeBid($rival['id'],$bike,'51.00');
        $service->placeBid($rival['id'],$camera,'30.00');
        $service->placeBid($buyer['id'],$lamp,'15.00');
        $expired=$create($seller['id'],'Completed demo: reading chair','A completed example with a qualifying winning bid and a recorded order.','Home & Garden','30.00','35.00',1);
        $service->placeBid($buyer['id'],$expired,'35.00');
        // The buyer also watches four finished auctions, so My Watchlist shows each outcome. This one they win.
        $service->watch($buyer['id'],$expired);
        $unsold=$create($seller['id'],'Completed demo: antique print','A completed example that did not attract any bids.','Collectibles','40.00','50.00',1);
        $stmt=$db->prepare('UPDATE Auction SET startsAt=?,endsAt=? WHERE auctionID=?');
        foreach([$expired,$unsold] as $id) $stmt->execute([gmdate('Y-m-d H:i:s',time()-172800),gmdate('Y-m-d H:i:s',time()-60),$id]);
        $service->settleDue();
        // A second Sports listing: this bidder shares a category, not an auction, with the bicycle bidders,
        // so the Recommended page shows category-based matches as well as shared-auction ones.
        $racket=$create($seller['id'],'Tennis racket','A lightly used graphite racket with a fresh grip and a padded cover.','Sports','18.00','22.00',3,['buy_now_price'=>'30.00']);
        $service->placeBid($both['id'],$racket,'18.00');

        // More running auctions: with these, every category has at least two and Browse needs a second page.
        // The racket above, the running shoes and the garden tools also have a buy-now price.
        $keyboard=$create($seller['id'],'Mechanical keyboard','A full-size keyboard with tactile switches. All keys tested; cable included.','Electronics','35.00','45.00',6,['item_condition'=>'Used — like new']);
        $headphones=$create($both['id'],'Noise-cancelling headphones','Over-ear headphones with a carry case. Battery holds a full day of use.','Electronics','40.00','',2,['bid_increment'=>'5.00']);
        $cookbooks=$create($both['id'],'Vegetarian cookbook set','Four cookbooks with a few marked pages. No reserve on this one.','Books','9.50','',7,['item_condition'=>'Used — fair']);
        $shoes=$create($both['id'],'Trail running shoes, size 9','Worn once on a short run. Sold with the original box.','Sports','22.00','30.00',5,['item_condition'=>'New','buy_now_price'=>'38.00']);
        $boardgame=$create($seller['id'],'Vintage strategy board game','All pieces counted and present. The box shows some shelf wear.','Collectibles','14.00','20.00',4);
        $tools=$create($seller['id'],'Garden hand tool set','A trowel, fork and pruning shears with ash handles, cleaned and oiled.','Home & Garden','28.00','35.00',6,['buy_now_price'=>'45.00']);
        $paperbacks=$create($seller['id'],'Science fiction paperbacks','Ten paperbacks from one shelf. Spines creased; all pages intact.','Books','11.00','',3,['item_condition'=>'Used — fair']);
        // Watchers are added before the bids, so they receive the bid notifications.
        $service->watch($rival['id'],$keyboard);
        $service->watch($rival['id'],$vinyl);
        $service->watch($both['id'],$camera);
        // A bidding contest on the keyboard: four bids, two buyers, ending above the reserve.
        $service->placeBid($buyer['id'],$keyboard,'35.00');
        $service->placeBid($rival['id'],$keyboard,'37.00');
        $service->placeBid($buyer['id'],$keyboard,'40.00');
        $service->placeBid($rival['id'],$keyboard,'46.00');
        $service->placeBid($rival['id'],$headphones,'40.00');
        // More finished examples: one sold and paid, one that ended below its reserve, one cancelled.
        $organiser=$create($seller['id'],'Completed demo: desk organiser','A completed example with two bidders and an order that has been paid.','Home & Garden','20.00','22.00',1);
        $service->placeBid($both['id'],$organiser,'22.00');
        $service->placeBid($rival['id'],$organiser,'24.00');
        $player=$create($seller['id'],'Completed demo: record player','A completed example whose only bid stayed below the reserve price.','Electronics','45.00','60.00',1);
        $service->placeBid($buyer['id'],$player,'45.00');
        // Watched by the buyer: the organiser sells to another buyer and the record player stays below its reserve.
        $service->watch($buyer['id'],$organiser);
        $service->watch($buyer['id'],$player);
        foreach([$organiser,$player] as $id) $stmt->execute([gmdate('Y-m-d H:i:s',time()-172800),gmdate('Y-m-d H:i:s',time()-60),$id]);
        $service->settleDue();
        // The organiser order is paid, and its buyer has rated the seller.
        foreach($service->orders($seller['id']) as $order) {
            if($order['auction_id']!==$organiser) continue;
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
