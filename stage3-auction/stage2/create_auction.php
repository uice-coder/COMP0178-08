<?php 
  if(session_status()===PHP_SESSION_NONE){
    session_start();
  }
if(
  !isset($_SESSION['csrf_token']) ||
  !is_string($_SESSION['csrf_token']) ||
  strlen($_SESSION['csrf_token']) !== 64
) {
  $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
  // If user is not logged in or not a seller, they should not be able to
  // use this page.
if (!isset($_SESSION['account_type']) || $_SESSION['account_type'] != 'seller') {
    header('Location: browse.php');
    exit;
}
require_once __DIR__ ."/db.php";
require_once __DIR__ ."/../src/PhotoStore.php";

$pdo=connect_db();

$stmt=$pdo->prepare("SELECT categoryID, name FROM Category ORDER By name");
$stmt->execute();

$categories=$stmt->fetchAll(PDO::FETCH_ASSOC);
include_once("header.php");
?>

<div class="container">

<!-- Create auction form -->
<div style="max-width: 800px; margin: 10px auto">
  <h2 class="my-3">Create new auction</h2>
  <div class="card">
    <div class="card-body">
      <!-- Note: This form does not do any dynamic / client-side / 
      JavaScript-based validation of data. It only performs checking after 
      the form has been submitted, and only allows users to try once. You 
      can make this fancier using JavaScript to alert users of invalid data
      before they try to send it, but that kind of functionality should be
      extremely low-priority / only done after all database functions are
      complete. -->
      <!-- A form that sends a file must use multipart/form-data. -->
      <form method="post" action="create_auction_result.php" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
        <div class="form-group row">
          <label for="auctionTitle" class="col-sm-2 col-form-label text-right">Title of auction</label>
          <div class="col-sm-10">
            <input type="text" class="form-control" id="auctionTitle" name="auctionTitle" maxlength="200" placeholder="e.g. Black mountain bike" required>
            <small id="titleHelp" class="form-text text-muted"><span class="text-danger">* Required.</span> A short description of the item you're selling, which will display in listings.</small>
          </div>
        </div>
        <div class="form-group row">
          <label for="auctionDetails" class="col-sm-2 col-form-label text-right">Details</label>
          <div class="col-sm-10">
            <textarea class="form-control" id="auctionDetails" name="auctionDetails" rows="4" required></textarea>
            <small id="detailsHelp" class="form-text text-muted">Full details of the listing to help bidders decide if it's what they're looking for.</small>
          </div>
        </div>
        <div class="form-group row">
          <label for="auctionCondition" class="col-sm-2 col-form-label text-right">Item condition</label>
          <div class="col-sm-10">
            <input type="text" class="form-control" id="auctionCondition" name="auctionCondition" maxlength="100" placeholder="e.g. New, Used - Good">
          </div>
        </div>
        <div class="form-group row">
          <label for="auctionPhoto" class="col-sm-2 col-form-label text-right">Photo</label>
          <div class="col-sm-10">
            <input type="file" class="form-control-file" id="auctionPhoto" name="auctionPhoto" accept="image/jpeg,image/png,image/webp" aria-describedby="photoHelp">
            <small id="photoHelp" class="form-text text-muted">Optional. One JPEG, PNG or WebP picture of the item, up to <?php echo PhotoStore::maxUploadText(); ?>.</small>
          </div>
        </div>
        <div class="form-group row">
          <label for="auctionCategory" class="col-sm-2 col-form-label text-right">Category</label>
          <div class="col-sm-10">
            <select class="form-control" id="auctionCategory" name="auctionCategory" required>
              <option value="" selected disabled>Choose...</option>
              <?php foreach($categories as $category):?>
                <option value="<?php echo (int)$category['categoryID'];?>">
                  <?php echo htmlspecialchars($category['name'],ENT_QUOTES, 'UTF-8');?></option>
              <?php endforeach; ?>
              
            </select>
            <small id="categoryHelp" class="form-text text-muted"><span class="text-danger">* Required.</span> Select a category for this item.</small>
          </div>
        </div>
        <div class="form-group row">
          <label for="auctionStartPrice" class="col-sm-2 col-form-label text-right">Starting price</label>
          <div class="col-sm-10">
	        <div class="input-group">
              <div class="input-group-prepend">
                <span class="input-group-text">£</span>
              </div>
              <input type="number" class="form-control" id="auctionStartPrice" name="auctionStartPrice" min="0.01" step="0.01" required>
            </div>
            <small id="startBidHelp" class="form-text text-muted"><span class="text-danger">* Required.</span> Initial bid amount.</small>
          </div>
        </div>
        <div class="form-group row">
          <label for="auctionBidIncrement" class="col-sm-2 col-form-label text-right">Bid increment</label>
          <div class="col-sm-10">
            <div class="input-group">
              <div class="input-group-prepend">
                <span class="input-group-text">£</span>
              </div>
              <input type="number" class="form-control" id="auctionBidIncrement" name="auctionBidIncrement" min="0.01" step="0.01" required>
            </div>
            <small class="form-text text-muted">*Required. Minimum increase between bids.</small>
          </div>
        </div>
        <div class="form-group row">
          <label for="auctionReservePrice" class="col-sm-2 col-form-label text-right">Reserve price</label>
          <div class="col-sm-10">
            <div class="input-group">
              <div class="input-group-prepend">
                <span class="input-group-text">£</span>
              </div>
              <input type="number" class="form-control" id="auctionReservePrice" name="auctionReservePrice" min="0.01" step="0.01">
            </div>
            <small id="reservePriceHelp" class="form-text text-muted">Optional. Auctions that end below this price will not go through. This value is not displayed in the auction listing.</small>
          </div>
        </div>
        <div class="form-group row">
          <label for="auctionBuyNowPrice" class="col-sm-2 col-form-label text-right">Buy-now price</label>
          <div class="col-sm-10">
            <div class="input-group">
              <div class="input-group-prepend">
                <span class="input-group-text">£</span>
              </div>
              <input type="number" class="form-control" id="auctionBuyNowPrice" name="auctionBuyNowPrice" min="0.01" step="0.01">
            </div>
            <small id="buyNowPriceHelp" class="form-text text-muted">Optional. A buyer can pay this price to buy the item at once, which ends the auction. It must be higher than the starting price and at least the reserve price.</small>
          </div>
        </div>
        <div class="form-group row">
          <label for="auctionEndDate" class="col-sm-2 col-form-label text-right">End date</label>
          <div class="col-sm-10">
            <input type="datetime-local" class="form-control" id="auctionEndDate" name="auctionEndDate" required>
            <small>Enter the end time in UTC.</small>
            <small id="endDateHelp" class="form-text text-muted"><span class="text-danger">* Required.</span> Day for the auction to end.</small>
          </div>
        </div>
        <button type="submit" class="btn btn-primary form-control">Create Auction</button>
      </form>
    </div>
  </div>
</div>

</div>


<?php include_once("footer.php")?>