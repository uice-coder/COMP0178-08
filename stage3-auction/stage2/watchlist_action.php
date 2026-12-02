<?php

require_once __DIR__."/db.php";
require_once __DIR__."/../src/AuctionService.php";

if(session_status()===PHP_SESSION_NONE){
    session_start();
}

if($_SERVER["REQUEST_METHOD"]!=="POST"){
    header('Allow: POST', true, 405);
    exit;
}

if(empty($_SESSION["userID"])){
    http_response_code(403);
    exit("You must be logged in to modify your watchlist.");
}

$submitted_token=$_POST["csrf_token"]?? null;
$session_token=$_SESSION["csrf_token"]?? null;

if(
    !is_string($submitted_token) ||
    !is_string($session_token) ||
    strlen($submitted_token)!==64 ||
    !hash_equals($session_token, $submitted_token)
) {
    http_response_code(403);
    exit("Your form expired. Please go back and try again.");
}

$id = filter_input(
    INPUT_POST,
    'auction_id',
    FILTER_VALIDATE_INT,
    ['options'=>['min_range'=>1]]
);
$action = $_POST["action"] ?? null;

if(!$id || !in_array($action, ['watch', 'unwatch'], true)){
    http_response_code(400);
    exit("Invalid request.");
}

try{
    $service = new AuctionService(connect_db());

    $service->watch(
        (int)$_SESSION["userID"],
        $id,
        $action === 'watch'
    );
} catch(DomainException $exception){
    http_response_code(422);
    exit(htmlspecialchars(
    $exception->getMessage(), ENT_QUOTES, 'UTF-8'
    ));
} catch(Throwable $exception){
    error_log($exception->getMessage());
    http_response_code(500);
    exit("An unexpected error occurred. Please try again later.");
}

header('Location: listing.php?item_id=' . urlencode($id), true, 303);
exit;