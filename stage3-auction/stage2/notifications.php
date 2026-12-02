<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/../src/AuctionService.php';
session_start();

if (empty($_SESSION['userID'])) {
    http_response_code(403);
    exit('Sign in to view your auction notifications.');
}
$service = new AuctionService(connect_db());
$service->settleDue();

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
        exit("Your form expired. Please go back and try again.");
    }

    if (($_POST['action'] ?? null) !== 'mark_all_read') {
        http_response_code(400);
        exit('Invalid notification action.');
    }
    try {
        $service->markRead((int) $_SESSION['userID']);
    } catch (Throwable $e) {
        error_log($e->getMessage());
        http_response_code(500);
        exit('Notifications could not be updated. Please try again.');
    }
    header('Location: notifications.php', true, 303);
    exit;
}
$notifications = $service->notifications((int)$_SESSION['userID']);
header('Cache-Control: no-store');
require __DIR__ . '/header.php';
?>
<main class="container mt-4">
  <h1>Auction notifications</h1>
  <?php if ($notifications): ?>
  <form method="POST" action="notifications.php">
    <input type="hidden" name="action" value="mark_all_read">
    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
    <button type="submit" class="btn btn-outline-primary mb-3">Mark all as read</button>
  </form>
  <?php endif; ?>
  <?php if (!empty($_SESSION['success_message'])): ?>
    <div class="alert alert-success" role="alert">
      <?php echo htmlspecialchars($_SESSION['success_message'], ENT_QUOTES, 'UTF-8'); ?>
    </div>
    <?php unset($_SESSION['success_message']); ?>
  <?php endif; ?>
  <?php if (!empty($_SESSION['error_message'])): ?>
    <div class="alert alert-danger" role="alert">
      <?php echo htmlspecialchars($_SESSION['error_message'], ENT_QUOTES, 'UTF-8'); ?>
    </div>
    <?php unset($_SESSION['error_message']); ?>
  <?php endif; ?>
  <?php if (!empty($notifications)): ?>
    <p>You have <?= count($notifications) ?> notification(s):</p>
  <?php else: ?>
    <p>You have no notifications.</p>
  <?php endif; ?>

  <ul>
    <?php foreach ($notifications as $notice): ?>
      <li>
        <span class="badge <?= $notice['read_at'] === null ? 'badge-primary' : 'badge-secondary' ?>"><?= $notice['read_at'] === null ? 'Unread' : 'Read' ?></span>
        <a href="listing.php?item_id=<?= (int)$notice['auction_id'] ?>">
          <?= htmlspecialchars($notice['message'], ENT_QUOTES, 'UTF-8') ?>
        </a>
        <small><?= htmlspecialchars($notice['created_at'], ENT_QUOTES, 'UTF-8') ?> UTC</small>
      </li>
    <?php endforeach; ?>
  </ul>
</main>
<?php require __DIR__ . '/footer.php'; ?>
