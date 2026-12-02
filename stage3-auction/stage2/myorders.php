<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/../src/AuctionService.php';
session_start();

if (empty($_SESSION['userID'])) {
    http_response_code(403);
    exit('Sign in to view your orders.');
}
try{
  $service = new AuctionService(connect_db());
  $service->settleDue();

  $dashboard = $service->dashboard((int) $_SESSION['userID']);
  $orders = $dashboard['orders'];
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    http_response_code(500);
    exit('Your orders are temporarily unavailable. Please try again.');
}

header('Cache-Control: no-store');
require __DIR__ . '/header.php';
?>
<main class="container mt-4">
  <h1>My Orders</h1>
  <?php if (!empty($orders)): ?>
    <ul>
      <?php foreach ($orders as $order): ?>
        <li>
          <strong>
            <?= htmlspecialchars(
              $order['title'],
              ENT_QUOTES | ENT_SUBSTITUTE,
              'UTF-8'
            ) ?>
          </strong>

          — £<?= number_format($order['winning_cents'] / 100, 2) ?>

          — <?= htmlspecialchars(
              ucwords(str_replace('_', ' ', $order['order_status'])),
              ENT_QUOTES | ENT_SUBSTITUTE,
              'UTF-8'
          ) ?>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php else: ?>
    <p>You have no orders.</p>
  <?php endif; ?>
</main>
<?php require __DIR__ . '/footer.php'; ?>
