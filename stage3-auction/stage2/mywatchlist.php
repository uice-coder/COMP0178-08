<?php

require_once __DIR__."/db.php";
require_once __DIR__."/../src/AuctionService.php";
require_once __DIR__."/utilities.php";

if(session_status()===PHP_SESSION_NONE){
    session_start();
}

if(empty($_SESSION["userID"])){
    http_response_code(403);
    exit("You must be logged in to view your watchlist.");
}

try{
    $service = new AuctionService(connect_db());

    $user = $service->user((int)$_SESSION['userID']);

    if(
        !$user
        || !in_array($user['role'], ['buyer', 'both'], true)
    ) {
        http_response_code(403);
        exit('A buyer account is required to view your watchlist.');
    }

    // Close auctions that have passed their end time before listing them.
    $service->settleDue();
    $watchlist = $service->watchlist((int) $user['id']);

} catch(Throwable $exception){
    error_log($exception->getMessage());
    http_response_code(500);
    exit("An unexpected error occurred. Please try again later.");
}

header('Cache-Control: no-store');
require __DIR__."/header.php";
?>

<main class="container mt-4">
    <h1>My Watchlist</h1>
    <?php if(empty($watchlist)): ?>
        <p>You have no auctions in your watchlist.</p>
        <a href="browse.php">Browse auctions</a>
    <?php else: ?>
        <ul class="list-group">
            <?php foreach($watchlist as $auction): ?>
                <?php
                print_listing_li(
                    $auction['id'],
                    $auction['title'],
                    $auction['description'],
                    $auction['current_cents']/100,
                    $auction['bid_count'],
                    new DateTimeImmutable(
                        $auction['ends_at'],
                        new DateTimeZone('UTC')
                    ),
                    // A badge and a note once the auction is no longer running.
                    watcher_outcome($auction),
                    null,
                    // The buy-now price while the auction is running.
                    $auction['outcome'] === 'running' && $auction['buy_now_cents'] !== null ? $auction['buy_now_cents'] / 100 : null,
                    $auction['photo_file']
                );
                ?>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</main>

<?php require __DIR__."/footer.php"; ?>