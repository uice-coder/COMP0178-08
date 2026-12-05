<?php
  session_start();
  require_once __DIR__ . '/utilities.php';
  require_once __DIR__ . '/db.php';
  $pdo=connect_db();
  // Get info from the URL:
  $item_id = filter_input(INPUT_GET,'item_id',FILTER_VALIDATE_INT);
  
  if(!$item_id || $item_id<=0){
    http_response_code(400);
    exit("Invalid auction ID.");
  }

  require_once __DIR__ . '/../src/AuctionService.php';
  $service = new AuctionService($pdo);
  $service->settleDue();
  try {
    $viewerId = !empty($_SESSION['userID']) ? (int)$_SESSION['userID'] : null;
    $auction = $service->auction($item_id, $viewerId);
  } catch (DomainException $exception) {
    http_response_code(404);
    exit('Auction not found.');
  }
  $title = $auction['title'];
  $description = $auction['description'];
  // The seller may leave the item condition empty; it is stored as NULL then.
  $condition = trim((string)($auction['item_condition'] ?? ''));
  $isOwnListing = !empty($_SESSION['userID']) && (int)$_SESSION['userID'] === (int)$auction['seller_id'];
  $current_price = $auction['current_cents'] / 100;
  $end_time = new DateTimeImmutable($auction['ends_at'], new DateTimeZone('UTC'));
  $status = $auction['status'];
  $nowSql = gmdate('Y-m-d H:i:s');
  $canBid = !empty($_SESSION['is_buyer'])
    && (int)$_SESSION['userID'] !== (int)$auction['seller_id']
    && $status === 'open' && $auction['starts_at'] <= $nowSql && $auction['ends_at'] > $nowSql;
  $refresh = ($_GET['refresh'] ?? null) === '1';
  header('Cache-Control: no-store');
  $feedback = $refresh ? null : ($_SESSION['bid_feedback'][$item_id] ?? null);
  if (!$refresh) {
    unset($_SESSION['bid_feedback'][$item_id]);
  }
  if ($canBid) {
    $_SESSION['bid_csrf'] ??= bin2hex(random_bytes(32));
  }
  // An optional price at which a buyer can buy the item at once. Ordinary bids stay below it.
  $buyNowCents = $auction['buy_now_cents'];
  $buyNowPrice = $buyNowCents === null ? null : number_format($buyNowCents / 100, 2, '.', '');
  $bidsLeft = $buyNowCents === null || $auction['min_bid_cents'] < $buyNowCents;

  // Calculate time to auction end:
  $now = new DateTime();
  
  if ($status === 'open' && $now < $end_time){
    $time_to_end = date_diff($now, $end_time);
    $time_remaining = ' (in ' . display_time_remaining($time_to_end) . ')';
  }
  
?>
<?php if (!$refresh): require __DIR__ . '/header.php'; ?>
<div class="container">
  <h1><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></h1>
  <?php if ($feedback !== null): ?>
    <p role="status"><?= htmlspecialchars($feedback, ENT_QUOTES, 'UTF-8') ?></p>
  <?php endif; ?>

<div class="row"> <!-- Row #2 with auction description + bidding info -->
  <div class="col-sm-8"> <!-- Left col with item info -->

    <!-- The item's photo, or a note when the seller gave none -->
    <?php if ($auction['photo_file'] !== null): ?>
      <div class="listing-photo mb-3">
        <img src="<?= htmlspecialchars(photo_url($auction['photo_file']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
             alt="Photo of <?= htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
      </div>
    <?php else: ?>
      <div class="listing-photo listing-photo-empty mb-3">The seller has not added a photo.</div>
    <?php endif; ?>

    <!-- Item details: the category links to Browse filtered to that category -->
    <ul class="list-unstyled">
      <li><strong>Category:</strong> <a class="category-name" href="browse.php?cat=<?= (int)$auction['category_id'] ?>"><?= htmlspecialchars($auction['category_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></a></li>
      <li>
        <strong>Seller:</strong> <?= htmlspecialchars($auction['seller_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?><?= $isOwnListing ? ' (you)' : '' ?>
        <!-- The average of the ratings buyers gave this seller after paid orders -->
        <?php $rating = $auction['seller_rating']; ?>
        <?php if ($rating['count'] > 0): ?>
          <span class="text-muted">· ★ <?= number_format($rating['average'], 1) ?> out of 5 (<?= $rating['count'] ?> <?= $rating['count'] === 1 ? 'rating' : 'ratings' ?>)</span>
        <?php else: ?>
          <span class="text-muted">· no ratings yet</span>
        <?php endif; ?>
      </li>
      <?php if ($condition !== ''): ?>
        <li><strong>Condition:</strong> <?= htmlspecialchars($condition, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></li>
      <?php endif; ?>
    </ul>

    <div class="itemDescription">
    <?php echo nl2br(htmlspecialchars($description, ENT_QUOTES, 'UTF-8')); ?>
    </div>

  </div>

  <div class="col-sm-4"> <!-- Right col with bidding info -->

<?php endif; ?>

<?php
  if (
    !$refresh
    && !empty($_SESSION['userID'])
    && !empty($_SESSION['is_buyer'])
    && (int)$_SESSION['userID'] !== (int)$auction['seller_id']
  ):
  ?>
  <form method="POST" action="watchlist_action.php" class="mb-3">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
    <input type="hidden" name="auction_id" value="<?= (int)$item_id ?>">
    
    <input type="hidden" name="action" value="<?= $auction['watching'] ? 'unwatch' : 'watch' ?>">
    <button type="submit" class="btn btn-outline-primary">
      <?= $auction['watching']
          ? 'Remove from watchlist'
          : 'Add to watchlist' ?>
     </button>
    </form>
    <?php endif; ?>
<?php
if(
  !$refresh
  && !empty($_SESSION['userID'])
  && !empty($_SESSION['is_seller'])
  && (int)$_SESSION['userID'] === (int)$auction['seller_id']
  && $status === 'open'
  && (int)$auction['bid_count'] === 0
  && $auction['ends_at'] > gmdate('Y-m-d H:i:s')
):
?>
  <!-- Until the first bid arrives, the seller can correct the listing or withdraw it. -->
  <form method="POST" action="cancel_auction.php" class="mb-3">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="auction_id" value="<?= (int)$item_id ?>">
    <a class="btn btn-outline-primary" href="edit_auction.php?item_id=<?= (int)$item_id ?>">Edit listing</a>
    <button type="submit" class="btn btn-danger">Cancel auction</button>
  </form>
<?php endif; ?>
<section id="auction-update" data-status="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>"
         data-refresh="listing.php?item_id=<?= $item_id ?>&amp;refresh=1">
<p><?= $auction['bid_count'] ? 'Current highest bid' : 'Starting price' ?>: £<?= number_format($current_price, 2) ?></p>
<p>Ends: <?= $end_time->format('j M H:i') ?> UTC<?= $time_remaining ?? '' ?></p>
<?php if ($auction['order']): ?>
  <p>Sold to <?= htmlspecialchars($auction['order']['winner_name'], ENT_QUOTES, 'UTF-8') ?>
    for £<?= number_format($auction['order']['winning_cents'] / 100, 2) ?><?= $auction['order']['bought_now'] ? ' with Buy now' : '' ?>.</p>
<?php elseif ($status === 'unsold'): ?>
  <p>Auction ended without a qualifying winning bid.</p>
<?php elseif ($status === 'cancelled'): ?>
  <p>Auction cancelled.</p>
<?php elseif ($auction['starts_at'] > $nowSql): ?>
  <p>Bidding has not opened yet.</p>
<?php endif; ?>

<?php if ($buyNowPrice !== null && $status === 'open' && $auction['ends_at'] > $nowSql): ?>
  <p>Buy-now price: £<?= number_format($buyNowCents / 100, 2) ?></p>
<?php endif; ?>
<?php if ($canBid && $buyNowPrice !== null): ?>
  <!-- Buying now ends the auction at once: the purchase is stored as the winning bid. -->
  <form method="POST" action="buy_now.php" class="mb-3">
    <input type="hidden" name="auction_id" value="<?= $item_id ?>">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['bid_csrf'], ENT_QUOTES, 'UTF-8') ?>">
    <button type="submit" class="btn btn-success">Buy now for £<?= number_format($buyNowCents / 100, 2) ?></button>
    <small class="form-text text-muted">This ends the auction at once, and you agree to pay the seller this price.</small>
  </form>
<?php endif; ?>
<?php if ($canBid && $bidsLeft): ?>
  <?php $minimum = number_format($auction['min_bid_cents'] / 100, 2, '.', ''); ?>
  <?php $maximum = $buyNowCents === null ? '99999999.99' : number_format(($buyNowCents - 1) / 100, 2, '.', ''); ?>
  <form method="POST" action="place_bid.php">
    <input type="hidden" name="auction_id" value="<?= $item_id ?>">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['bid_csrf'], ENT_QUOTES, 'UTF-8') ?>">
    <label for="bid">Your bid (£) · Minimum £<?= $minimum ?><?= $buyNowPrice !== null ? ' · Below £' . $buyNowPrice : '' ?></label>
    <input type="number" class="form-control" id="bid" name="amount"
           min="<?= $minimum ?>" max="<?= $maximum ?>" step="0.01" required>
    <button type="submit" class="btn btn-primary">Place bid</button>
  </form>
<?php elseif ($canBid): ?>
  <p>The next bid would reach the buy-now price, so this item can only be bought now.</p>
<?php endif; ?>
<h2>Bid history</h2>
<?php if (!$auction['bids']): ?>
  <p>No bids yet.</p>
<?php else: ?>
  <table class="table">
    <thead><tr><th>Bidder</th><th>Amount</th><th>Time (UTC)</th></tr></thead>
    <tbody>
      <?php foreach ($auction['bids'] as $bid): ?>
        <tr>
          <td><?= htmlspecialchars($bid['buyer_name'], ENT_QUOTES, 'UTF-8') ?></td>
          <td>£<?= number_format($bid['amount_cents'] / 100, 2) ?></td>
          <td><?= htmlspecialchars($bid['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
</section>
<?php if (!$refresh): ?>
</div>
</div>
</div>
<script src="auction-updates.js" defer></script>
<?php require __DIR__ . '/footer.php'; endif; ?>
