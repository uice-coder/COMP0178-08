<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/../src/AuctionService.php';
session_start();

// The "Buy now" button on the auction page posts here. It uses the same form token as the bid form.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Use the Buy now button on the auction page.');
}
if (empty($_SESSION['userID'])) {
    http_response_code(403);
    exit('Sign in as a buyer to buy this item.');
}
$token = $_POST['csrf'] ?? null;
$expected = $_SESSION['bid_csrf'] ?? null;
if (!is_string($token) || !is_string($expected) || !hash_equals($expected, $token)) {
    http_response_code(403);
    exit('Refresh the auction page and try again.');
}
$id = filter_input(INPUT_POST, 'auction_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id) {
    http_response_code(400);
    exit('Select a valid auction.');
}

try {
    $service = new AuctionService(connect_db());
    $service->buyNow((int)$_SESSION['userID'], $id);
    $_SESSION['bid_feedback'][$id] = 'You bought this item. It is under My Orders.';
} catch (DomainException $exception) {
    // For example: another buyer was faster, or the auction has just ended.
    $_SESSION['bid_feedback'][$id] = $exception->getMessage();
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    http_response_code(500);
    exit('The purchase could not be processed. Refresh the auction before retrying.');
}
header('Location: listing.php?item_id=' . $id, true, 303);
