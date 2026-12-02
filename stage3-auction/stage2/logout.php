<?php

session_start();

if($_SERVER["REQUEST_METHOD"]!=="POST"){
    header('Allow: POST', true, 405);
    exit;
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

$_SESSION=[];

if(ini_get("session.use_cookies")){
    $params=session_get_cookie_params();
    setcookie(session_name(), '',[
        'expires'=>time()-42000,
        'path'=>$params["path"],
        'domain'=>$params["domain"],
        'secure'=>$params["secure"],
        'httponly'=>$params["httponly"],
        'samesite'=>$params["samesite"]??"Lax"
    ]);
}

session_destroy();

header('Location: index.php', true, 303);
exit;