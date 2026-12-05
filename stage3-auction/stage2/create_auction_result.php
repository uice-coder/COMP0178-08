<?php 
if(session_status()===PHP_SESSION_NONE){
    session_start();
}

if(!isset($_SESSION["account_type"]) || $_SESSION["account_type"]!="seller" || !isset($_SESSION["userID"])){
    header("Location: browse.php");
    exit;
}

if($_SERVER["REQUEST_METHOD"]!=="POST"){
    header("Location: create_auction.php");
    exit;
}
// This function takes the form data and adds the new auction to the database.

// When the photo makes the request larger than the server accepts, PHP drops every form field.
if(empty($_POST) && (int)($_SERVER["CONTENT_LENGTH"]??0)>0){
    http_response_code(413);
    exit("The upload is too large. Go back and choose a smaller photo.");
}

$submitted_token=$_POST["csrf_token"]?? null;
$session_token=$_SESSION["csrf_token"]?? null;

if(!is_string($submitted_token) || !is_string($session_token) || strlen($session_token) !== 64 || !hash_equals($session_token, $submitted_token)){
    http_response_code(403);
    exit("Invalid CSRF token.");
}
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/../src/PhotoStore.php";

$photos=new PhotoStore(photo_dir());
$photoFile=null;

try{
    $pdo=connect_db();
    $sellerID=$_SESSION["userID"];

// Read the form fields and validate them before anything is written.

    $title=trim($_POST["auctionTitle"]??"");
    $description=trim($_POST["auctionDetails"]??"");
    $itemCondition=trim($_POST["auctionCondition"]??"");
    $categoryID=$_POST["auctionCategory"]??"";
    $startingPrice=$_POST["auctionStartPrice"]??"";
    $bidIncrement=$_POST["auctionBidIncrement"]??"";
    $reservePrice=$_POST["auctionReservePrice"]??"";
    $buyNowPrice=$_POST["auctionBuyNowPrice"]??"";
    $endDate=$_POST["auctionEndDate"]??"";

    if($title===""||strlen($title)>200){
        exit("Please enter a valid auction title.");
    }
    if($description===""){
        exit("Auction details are required.");
    }
    if(strlen($itemCondition)>100){
        exit("Item condition is too long.");
    }
    if(!filter_var($categoryID, FILTER_VALIDATE_INT) || $categoryID<=0){
        exit("Please select a valid category.");
    }
    $stmt=$pdo->prepare("SELECT categoryID FROM Category WHERE categoryID=?");

    $stmt->execute([$categoryID]);

    if(!$stmt->fetch()){
        exit("The selected category does not exist.");
    }

    $validMoney=function($value){
        return is_string($value)
            && preg_match('/^\d+(\.\d{1,2})?$/', $value)
            && (float)$value>0
            && (float)$value<=99999999.99;
    };

    if(!$validMoney($startingPrice)){
        exit("Please enter a valid starting price.");
    }
    if(!$validMoney($bidIncrement)){
        exit("Please enter a valid bid increment.");
    }
    if($reservePrice!=""){
        if(!$validMoney($reservePrice) || (float)$reservePrice<(float)$startingPrice){
            exit("Reserve price must be at least the starting price.");
        }
    }else{
        $reservePrice=null;
    }
    // The buy-now price is optional: above the starting price, and not below the reserve.
    if($buyNowPrice!=""){
        if(!$validMoney($buyNowPrice) || (float)$buyNowPrice<=(float)$startingPrice){
            exit("Buy-now price must be higher than the starting price.");
        }
        if($reservePrice!==null && (float)$buyNowPrice<(float)$reservePrice){
            exit("Buy-now price must be at least the reserve price.");
        }
    }else{
        $buyNowPrice=null;
    }
    $end=DateTimeImmutable::createFromFormat(
        "!Y-m-d\TH:i",
        $endDate,
        new DateTimeZone("UTC")
    );

    if(!$end||$end->format("Y-m-d\TH:i")!==$endDate){
        exit("Please enter a valid end date.");
    }

    $start=new DateTimeImmutable("now", new DateTimeZone("UTC"));

    if($end<=$start){
        exit("End date must be later than the start date.");
    }

    $startsAt=$start->format("Y-m-d H:i:s");
    $endsAt=$end->format("Y-m-d H:i:s");

    $itemCondition=$itemCondition===""?null:$itemCondition;

    // The photo is optional. It is checked and stored last, so a form with another mistake leaves no file behind.
    try{
        $photoFile=$photos->saveUpload($_FILES["auctionPhoto"]??null);
    }catch(DomainException $e){
        exit(htmlspecialchars($e->getMessage(), ENT_QUOTES, "UTF-8"));
    }

    // All checks passed: insert the auction.
    $stmt=$pdo->prepare(
        "INSERT INTO Auction
        (sellerID,categoryID,title,description,itemCondition,
        startingPrice,reservePrice, buyNowPrice, photoFile, bidIncrement, startsAt, endsAt)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,?)"
    );

    $stmt->execute([
        $sellerID, 
        $categoryID, 
        $title, 
        $description, 
        $itemCondition, 
        $startingPrice, 
        $reservePrice, 
        $buyNowPrice,
        $photoFile,
        $bidIncrement, 
        $startsAt, 
        $endsAt
    ]);

    $auctionID=$pdo->lastInsertId();

}catch(PDOException $e){
    // The auction was not saved, so its photo is not kept either.
    $photos->delete($photoFile);
    error_log($e->getMessage());
    http_response_code(500);
    exit("Auction creation failed. Please try again.");
}catch(RuntimeException $e){
    // The photo folder is missing or cannot be written to.
    error_log($e->getMessage());
    http_response_code(500);
    exit("The photo could not be stored. Go back and try again, or create the auction without a photo.");
}
include_once("header.php")?>

<div class="container my-5">

<?php
// If all is successful, let user know.
echo('<div class="text-center">Auction successfully created! <a href="listing.php?item_id=' .$auctionID .'">View your new listing.</a></div>');

?>

</div>


<?php include_once("footer.php")?>