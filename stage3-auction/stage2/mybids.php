<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/utilities.php';
require_once __DIR__ . '/../src/AuctionService.php';
session_start();
if (empty($_SESSION['userID']) || empty($_SESSION['is_buyer'])) {
    http_response_code(403);
    exit('Sign in as a buyer to view your bids.');
}

try {
    $service = new AuctionService(connect_db());
    // Close auctions that have passed their end time, so each result shown is final.
    $service->settleDue();
    $standings = $service->bidStandings((int)$_SESSION['userID']);
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    http_response_code(500);
    exit('Your bids are temporarily unavailable. Please try again.');
}

// The text and Bootstrap badge colour shown for each standing.
$labels = [
    'winning' => ['Winning', 'badge-success'],
    'outbid' => ['Outbid', 'badge-warning'],
    'won' => ['Won', 'badge-success'],
    'lost' => ['Lost', 'badge-secondary'],
    'unsold' => ['Not sold', 'badge-secondary'],
    'closing' => ['Ended', 'badge-secondary'],
];

header('Cache-Control: no-store');
require __DIR__ . '/header.php';
?>
<main class="container mt-4">
  <h1>My bids</h1>
  <?php if (!$standings): ?>
    <p>You have not placed any bids yet.</p>
    <a href="browse.php">Browse auctions</a>
  <?php else: ?>
    <div class="table-responsive">
      <table class="table">
        <thead>
          <tr>
            <th>Auction</th>
            <th>Your highest bid</th>
            <th>Highest bid</th>
            <th>Your bids</th>
            <th>Ends (UTC)</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($standings as $row): ?>
            <?php
              [$label, $badge] = $labels[$row['standing']] ?? ['Ended', 'badge-secondary'];
              $end = new DateTimeImmutable($row['ends_at'], new DateTimeZone('UTC'));
            ?>
            <tr>
              <td>
                <a href="listing.php?item_id=<?= $row['id'] ?>">
                  <?= htmlspecialchars($row['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                </a>
              </td>
              <td>£<?= number_format($row['your_max_cents'] / 100, 2) ?></td>
              <td>£<?= number_format($row['current_cents'] / 100, 2) ?></td>
              <td><?= $row['your_bid_count'] ?></td>
              <td class="text-nowrap">
                <?= $end->format('j M H:i') ?>
                <?php if ($row['running']): ?>
                  (in <?= display_time_remaining(date_diff(new DateTime(), $end)) ?>)
                <?php endif; ?>
              </td>
              <td>
                <span class="badge <?= $badge ?>"><?= $label ?></span>
                <?php if ($row['standing'] === 'outbid'): ?>
                  <small>Bid £<?= number_format($row['min_bid_cents'] / 100, 2) ?> or more to lead.</small>
                <?php elseif ($row['standing'] === 'won'): ?>
                  <small><a href="myorders.php">See My Orders</a></small>
                <?php elseif ($row['standing'] === 'unsold'): ?>
                  <small>The reserve price was not met.</small>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</main>
<?php require __DIR__ . '/footer.php'; ?>
