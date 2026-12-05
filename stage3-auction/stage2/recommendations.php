<?php

require_once __DIR__.'/db.php';
require_once __DIR__.'/../src/AuctionService.php';
require_once __DIR__.'/utilities.php';

if(session_status()===PHP_SESSION_NONE){
    session_start();
}

if (empty($_SESSION["userID"])){
    header('Location: index.php', true, 303);
    exit;
}

try {
    $service = new AuctionService(connect_db());

    $user = $service->user((int)$_SESSION['userID']);

    if(
        !$user ||
        !in_array($user['role'], ['buyer', 'both'], true)
    ) {
        http_response_code(403);
        exit("Only buyers can access this page.");
    }

    // Close auctions that have passed their end time before choosing what to recommend.
    $service->settleDue();
    $recommendations = $service->recommendations((int)$_SESSION['userID']);
} catch (Throwable $e) {
    http_response_code(500);
    error_log($e->getMessage());
    exit("An error occurred while fetching recommendations.");
}

header('Cache-Control: no-store');

require_once __DIR__.'/header.php';
?>

<main class="container mt-4">
    <h1>Recommended auctions</h1>
    <p>
        These are auctions that other buyers are currently bidding on, where those buyers have bid on the same auctions or the same categories as you. New buyers may not have recommendations yet.
    </p>
    <?php if (empty($recommendations)): ?>
        <p>No recommendations available at this time.</p>
    <a href="browse.php">Browse auctions</a>
    <?php else: ?>
        <ul class="list-group">
            <?php foreach ($recommendations as $auction): ?>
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
                    null,
                    null,
                    // Recommended auctions are running, so a buy-now price is shown when there is one.
                    $auction['buy_now_cents'] !== null ? $auction['buy_now_cents'] / 100 : null,
                    $auction['photo_file']
                );
                ?>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</main>

<?php require_once __DIR__.'/footer.php'; ?>