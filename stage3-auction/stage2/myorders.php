<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/utilities.php';
require_once __DIR__ . '/../src/AuctionService.php';
session_start();

if (empty($_SESSION['userID'])) {
    http_response_code(403);
    exit('Sign in to view your orders.');
}
$userId = (int) $_SESSION['userID'];

try {
    $service = new AuctionService(connect_db());

    // The seller's "Mark as paid" button and the buyer's "Rate seller" form post back to this page.
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $submitted_token = $_POST['csrf_token'] ?? null;
        $session_token = $_SESSION['csrf_token'] ?? null;

        if (
            !is_string($submitted_token) ||
            !is_string($session_token) ||
            strlen($submitted_token) !== 64 ||
            !hash_equals($session_token, $submitted_token)
        ) {
            http_response_code(403);
            exit('Your form expired. Please go back and try again.');
        }

        $action = $_POST['action'] ?? null;
        if ($action !== 'mark_paid' && $action !== 'rate') {
            http_response_code(400);
            exit('Invalid order action.');
        }

        $orderId = filter_input(
            INPUT_POST,
            'order_id',
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if (!$orderId) {
            http_response_code(400);
            exit('Invalid order ID.');
        }

        try {
            if ($action === 'mark_paid') {
                $service->completeOrder($userId, $orderId);
                $done = 'Order marked as paid. The buyer has been notified.';
            } else {
                $stars = filter_input(
                    INPUT_POST,
                    'stars',
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1, 'max_range' => 5]]
                );
                $comment = $_POST['comment'] ?? '';
                if (!$stars || !is_string($comment)) {
                    http_response_code(400);
                    exit('Choose a rating from 1 to 5 stars.');
                }
                $service->rateOrder($userId, $orderId, $stars, $comment);
                $done = 'Your rating has been saved. The seller has been notified.';
            }
        } catch (DomainException $exception) {
            http_response_code(422);
            exit(htmlspecialchars($exception->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        }

        $_SESSION['order_feedback'] = $done;
        header('Location: myorders.php', true, 303);
        exit;
    }

    $service->settleDue();
    $orders = $service->orders($userId);
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    http_response_code(500);
    exit('Your orders are temporarily unavailable. Please try again.');
}

$bought = array_values(array_filter($orders, fn($order) => $order['role'] === 'bought'));
$sold = array_values(array_filter($orders, fn($order) => $order['role'] === 'sold'));

// Each section: heading, name of the other party's column, its orders, text when empty, name of the rating column.
$sections = [];
if (!empty($_SESSION['is_buyer']) || $bought) {
    $sections[] = ['Bought', 'Seller', $bought, 'You have not won an auction yet.', 'Your rating'];
}
if (!empty($_SESSION['is_seller']) || $sold) {
    $sections[] = ['Sold', 'Buyer', $sold, 'None of your auctions has sold yet.', 'Buyer\'s rating'];
}

$feedback = $_SESSION['order_feedback'] ?? null;
unset($_SESSION['order_feedback']);
$escape = fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

header('Cache-Control: no-store');
require __DIR__ . '/header.php';
?>
<main class="container mt-4">
  <h1>My Orders</h1>
  <?php if (is_string($feedback)): ?>
    <div class="alert alert-success" role="status"><?= $escape($feedback) ?></div>
  <?php endif; ?>

  <?php foreach ($sections as [$heading, $otherParty, $rows, $emptyText, $ratingHeading]): ?>
    <h2 class="h4 mt-4"><?= $heading ?></h2>
    <?php if (!$rows): ?>
      <p><?= $emptyText ?></p>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table">
          <thead>
            <tr>
              <th>Item</th>
              <th><?= $otherParty ?></th>
              <th>Price</th>
              <th>Sold (UTC)</th>
              <th>Status</th>
              <th><?= $ratingHeading ?></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($rows as $order): ?>
              <?php $soldAt = new DateTimeImmutable($order['created_at'], new DateTimeZone('UTC')); ?>
              <tr>
                <td>
                  <a href="listing.php?item_id=<?= $order['auction_id'] ?>">
                    <?= $escape($order['title']) ?>
                  </a>
                </td>
                <td>
                  <?= $escape($order['other_name']) ?><br>
                  <small><a href="mailto:<?= $escape($order['other_email']) ?>"><?= $escape($order['other_email']) ?></a></small>
                </td>
                <td>£<?= number_format($order['winning_cents'] / 100, 2) ?></td>
                <td class="text-nowrap"><?= $soldAt->format('j M H:i') ?></td>
                <td>
                  <?php if ($order['order_status'] === 'completed'): ?>
                    <?php $paidAt = new DateTimeImmutable($order['completed_at'], new DateTimeZone('UTC')); ?>
                    <span class="badge badge-success">Completed</span>
                    <small class="text-nowrap">Paid <?= $paidAt->format('j M H:i') ?></small>
                  <?php else: ?>
                    <span class="badge badge-warning">Awaiting payment</span>
                    <?php if ($order['role'] === 'sold'): ?>
                      <form method="POST" action="myorders.php" class="d-inline">
                        <input type="hidden" name="action" value="mark_paid">
                        <input type="hidden" name="order_id" value="<?= $order['order_id'] ?>">
                        <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['csrf_token']) ?>">
                        <button type="submit" class="btn btn-sm btn-outline-primary ml-2">Mark as paid</button>
                      </form>
                    <?php else: ?>
                      <small>Pay the seller. They confirm it here.</small>
                    <?php endif; ?>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if ($order['rating_stars'] !== null): ?>
                    <?= rating_stars($order['rating_stars']) ?>
                    <?php if ($order['rating_comment'] !== null): ?>
                      <br><small><?= $escape($order['rating_comment']) ?></small>
                    <?php endif; ?>
                  <?php elseif ($order['order_status'] !== 'completed'): ?>
                    <small class="text-muted">After payment</small>
                  <?php elseif ($order['role'] === 'bought'): ?>
                    <!-- The buyer rates the seller once the seller has confirmed payment. -->
                    <form method="POST" action="myorders.php" class="form-inline" style="min-width: 17rem">
                      <input type="hidden" name="action" value="rate">
                      <input type="hidden" name="order_id" value="<?= $order['order_id'] ?>">
                      <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['csrf_token']) ?>">
                      <label class="sr-only" for="stars-<?= $order['order_id'] ?>">Stars</label>
                      <select name="stars" id="stars-<?= $order['order_id'] ?>" class="form-control form-control-sm mr-1 mb-1" required>
                        <option value="">Stars</option>
                        <?php foreach ([5 => 'excellent', 4 => 'good', 3 => 'fair', 2 => 'poor', 1 => 'bad'] as $value => $word): ?>
                          <option value="<?= $value ?>"><?= $value ?> – <?= $word ?></option>
                        <?php endforeach; ?>
                      </select>
                      <label class="sr-only" for="comment-<?= $order['order_id'] ?>">Comment for the seller (optional)</label>
                      <input type="text" name="comment" id="comment-<?= $order['order_id'] ?>" maxlength="500"
                             class="form-control form-control-sm mr-1 mb-1" placeholder="Comment (optional)">
                      <button type="submit" class="btn btn-sm btn-outline-primary mb-1">Rate seller</button>
                    </form>
                  <?php else: ?>
                    <small class="text-muted">Not rated yet</small>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  <?php endforeach; ?>
</main>
<?php require __DIR__ . '/footer.php'; ?>
