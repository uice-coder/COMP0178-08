<?php
  // FIXME: At the moment, I've allowed these values to be set manually.
  // But eventually, with a database, these should be set automatically
  // ONLY after the user's login credentials have been verified via a 
  // database query.
  if(session_status()===PHP_SESSION_NONE){
    session_start();
  }
    if(
      !is_string($_SESSION['csrf_token'] ?? null) ||
      strlen($_SESSION['csrf_token']) !== 64
    ) {
      $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    // The number of unread notifications, shown next to Notifications in the navigation bar.
    // If the database cannot be read, the page still loads and the number is left out.
    $nav_unread = 0;
    if (!empty($_SESSION['userID'])) {
      try {
        require_once __DIR__ . '/db.php';
        require_once __DIR__ . '/../src/AuctionService.php';
        $nav_unread = (new AuctionService(connect_db()))->unreadCount((int) $_SESSION['userID']);
      } catch (Throwable $nav_error) {
        error_log($nav_error->getMessage());
      }
    }
    ?>



<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
  
  <!-- Bootstrap and FontAwesome CSS -->
  <link rel="stylesheet" href="css/bootstrap.min.css">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/4.7.0/css/font-awesome.min.css">

  <!-- Custom CSS file -->
  <link rel="stylesheet" href="css/custom.css">

  <title>Auction-it</title>
</head>


<body>

<!-- Navbars -->
<nav class="navbar navbar-expand-lg navbar-light bg-light mx-2">
  <!-- The logo is a picture of the site's name, so its alt text is the name. -->
  <a class="navbar-brand py-0" href="#"><img class="site-logo" src="img/logo.svg" alt="Auction-it" width="162" height="44"></a>
  <ul class="navbar-nav ml-auto">
    <li class="nav-item">
    
<?php
  // Displays either login or logout on the right, depending on user's
  // current status (session).
  if (isset($_SESSION['logged_in']) && $_SESSION['logged_in'] == true) {
    echo '
      <form method="POST" action="logout.php">
        <input type="hidden" name="csrf_token" value="' . htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') . '">
        <button type="submit" class="btn nav-link">Logout</button>
      </form>';
  }
  else {
    echo '<button type="button" class="btn nav-link" data-toggle="modal" data-target="#loginModal">Login</button>';
  }
?>

    </li>
  </ul>
</nav>
<nav class="navbar navbar-expand-lg navbar-dark bg-dark">
  <ul class="navbar-nav align-middle">
	<li class="nav-item mx-1">
      <a class="nav-link" href="browse.php">Browse</a>
    </li>
<?php if (!empty($_SESSION['userID'])): ?>
    <li class="nav-item"><a class="nav-link" href="notifications.php">Notifications<?php if ($nav_unread > 0): ?> <span class="badge badge-primary"><?= $nav_unread ?><span class="sr-only"> unread</span></span><?php endif; ?></a></li>
    <li class="nav-item"><a class="nav-link" href="myorders.php">My Orders</a></li>
<?php endif; ?>
<?php
  if (!empty($_SESSION['userID']) && !empty($_SESSION['is_buyer'])) {
  echo('
  <li class="nav-item mx-1">
      <a class="nav-link" href="mywatchlist.php">My Watchlist</a>
    </li>

	<li class="nav-item mx-1">
      <a class="nav-link" href="mybids.php">My Bids</a>
    </li>

  <li class="nav-item mx-1">
      <a class="nav-link" href="recommendations.php">Recommended</a>
    </li>
	');
  }
  if (!empty($_SESSION['userID']) && !empty($_SESSION['is_seller'])) {
  echo('
	<li class="nav-item mx-1">
      <a class="nav-link" href="mylistings.php">My Listings</a>
    </li>
	<li class="nav-item ml-3">
      <a class="nav-link btn border-light" href="create_auction.php">+ Create auction</a>
    </li>');
  }
?>
  </ul>
</nav>

<!-- Login modal -->
<div class="modal fade" id="loginModal">
  <div class="modal-dialog">
    <div class="modal-content">

      <!-- Modal Header -->
      <div class="modal-header">
        <h4 class="modal-title">Login</h4>
      </div>

      <!-- Modal body -->
      <div class="modal-body">
        <form method="POST" action="login_result.php">
          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
          <div class="form-group">
            <label for="email">Email</label>
            <input type="email" class="form-control" id="email" name="email" placeholder="Email" required>
          </div>
          <div class="form-group">
            <label for="password">Password</label>
            <input type="password" class="form-control" id="password" name="password" placeholder="Password" required>
          </div>
          <button type="submit" class="btn btn-primary form-control">Sign in</button>
        </form>
        <div class="text-center">or <a href="register.php">create an account</a></div>
      </div>

    </div>
  </div>
</div> <!-- End modal -->