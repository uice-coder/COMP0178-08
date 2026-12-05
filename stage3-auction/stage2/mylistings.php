<?php 
  if(session_status()===PHP_SESSION_NONE){
    session_start();
  }
  if (!isset($_SESSION["userID"]) || !isset($_SESSION["account_type"])||$_SESSION["account_type"]!=="seller"){
    header("Location: browse.php");
    exit;
  }

  require_once __DIR__ . "/db.php";
  require_once __DIR__ . "/../src/AuctionService.php";

  // Close auctions that have passed their end time, so the outcome shown for each listing is final.
  try {
    $pdo=connect_db();
    (new AuctionService($pdo))->settleDue();
  } catch (Throwable $exception) {
    error_log($exception->getMessage());
    http_response_code(500);
    exit("Your listings are temporarily unavailable. Please try again.");
  }
?>

<?php include_once("header.php")?>
<?php require("utilities.php")?>

<div class="container">

<h2 class="my-3">My listings</h2>

<?php
  // This page is for showing a user the auction listings they've made.
  // It will be pretty similar to browse.php, except there is no search bar.
  // This can be started after browse.php is working with a database.
  // Feel free to extract out useful functions from browse.php and put them in
  // the shared "utilities.php" where they can be shared by multiple files.
  
  
  // Load this seller's auctions. The three extra LEFT JOINs find the order of a
  // sold auction, its winning bid and the winner's name; they are NULL otherwise.
  $seller_id=$_SESSION["userID"];

  $stmt=$pdo->prepare(
    "SELECT Auction.*, COALESCE(b.highest_bid, startingPrice) AS current_price,
            COALESCE(b.bid_count, 0) AS bid_count,
            SaleOrder.status AS order_status,
            winner.firstName AS winner_first_name, winner.lastName AS winner_last_name
     FROM Auction LEFT JOIN (
       SELECT auctionID AS bid_auction_id, MAX(CAST(amount AS DECIMAL(10,2))) AS highest_bid,
              COUNT(*) AS bid_count FROM Bid GROUP BY auctionID
     ) b ON b.bid_auction_id = Auction.auctionID
     LEFT JOIN SaleOrder ON SaleOrder.auctionID = Auction.auctionID
     LEFT JOIN Bid winning_bid ON winning_bid.auctionID = SaleOrder.auctionID
                              AND winning_bid.bidID = SaleOrder.winningBidID
     LEFT JOIN `User` winner ON winner.userID = winning_bid.buyerID
     WHERE sellerID = :sellerID
     ORDER BY startsAt DESC"
  );

  $stmt->execute(["sellerID"=>$seller_id]);
  
  // Print each auction as a list item, or a notice if there are none.
  $auction=$stmt->fetch(PDO::FETCH_ASSOC);

  if(!$auction){
    echo "<p>You have not created any auctions yet.</p>";
  }
  else{
    echo'<ul class="list-group">';

    do{
      $item_id=$auction["auctionID"];
      $title=$auction["title"];
      $description=$auction["description"];
      $current_price=$auction["current_price"];
      $num_bids=(int)$auction["bid_count"];
      $end_date=new DateTime($auction["endsAt"]);

      // The seller sees the buy-now price of their running auctions under the time remaining.
      $outcome=seller_outcome($auction, $num_bids, $end_date);
      print_listing_li(
        $item_id,
        $title,
        $description,
        $current_price,
        $num_bids,
        $end_date,
        $outcome,
        null,
        $outcome[0]==="Running" ? $auction["buyNowPrice"] : null,
        $auction["photoFile"]
      );
    } while($auction=$stmt->fetch(PDO::FETCH_ASSOC));

    echo'</ul>';
  }
?>

</div>

<?php include_once("footer.php")?>