<?php

// display_time_remaining:
// Helper function to help figure out what time to display
function display_time_remaining($interval) {

    if ($interval->days == 0 && $interval->h == 0) {
      // Less than one hour remaining: print mins + seconds:
      $time_remaining = $interval->format('%im %Ss');
    }
    else if ($interval->days == 0) {
      // Less than one day remaining: print hrs + mins:
      $time_remaining = $interval->format('%hh %im');
    }
    else {
      // At least one day remaining: print days + hrs:
      $time_remaining = $interval->format('%ad %hh');
    }

  return $time_remaining;

}

// seller_outcome:
// Works out what the seller's own list shows for one auction row:
// [badge text, Bootstrap badge class, short note].
function seller_outcome($auction, $num_bids, $end_time) {
  $money = function ($amount) { return '£' . number_format((float) $amount, 2); };
  $pence = function ($amount) { return (int) round((float) $amount * 100); };
  $reserve = $auction['reservePrice'];
  $highest = $auction['current_price'];
  $reserve_met = $num_bids > 0 && ($reserve === null || $pence($highest) >= $pence($reserve));

  if ($auction['status'] === 'open' && $end_time > new DateTime()) {
    if ($num_bids == 0) {
      $note = 'No bids yet.';
    }
    else if ($reserve === null) {
      $note = '';
    }
    else if ($reserve_met) {
      $note = 'Reserve of ' . $money($reserve) . ' met.';
    }
    else {
      $note = 'Highest bid is below the reserve of ' . $money($reserve) . '.';
    }
    return ['Running', 'badge-primary', $note];
  }
  if ($auction['status'] === 'sold') {
    $winner = trim($auction['winner_first_name'] . ' ' . $auction['winner_last_name']);
    $payment = $auction['order_status'] === 'completed' ? 'Payment received.' : 'Payment awaited.';
    return ['Sold', 'badge-success', 'To ' . $winner . ' for ' . $money($highest) . '. ' . $payment];
  }
  if ($auction['status'] === 'unsold') {
    if ($num_bids == 0) {
      return ['Not sold', 'badge-secondary', 'No bids.'];
    }
    return ['Not sold', 'badge-secondary', 'The highest bid of ' . $money($highest) . ' was below the reserve of ' . $money($reserve) . '.'];
  }
  if ($auction['status'] === 'cancelled') {
    return ['Cancelled', 'badge-secondary', ''];
  }
  return ['Ended', 'badge-secondary', ''];
}

// finished_outcome:
// How a finished auction ended, for anyone looking at it: used by the Browse list of finished auctions.
// Returns [badge text, badge class, note] for print_listing_li.
// The reserve price itself is not shown: only the seller sees it.
function finished_outcome($status, $price, $num_bids) {
  if ($status === 'sold') {
    return ['Sold', 'badge-success', 'Sold for £' . number_format((float) $price, 2) . '.'];
  }
  if ($status === 'unsold') {
    if ($num_bids == 0) {
      return ['Not sold', 'badge-secondary', 'No bids.'];
    }
    return ['Not sold', 'badge-secondary', 'The reserve price was not met.'];
  }
  if ($status === 'cancelled') {
    return ['Cancelled', 'badge-secondary', 'The seller cancelled this auction.'];
  }
  // Past its end time and not closed yet.
  return ['Ended', 'badge-secondary', ''];
}

// watcher_outcome:
// What a buyer sees on My Watchlist once a watched auction is no longer running.
// Returns [badge text, badge class, note] for print_listing_li, or null while the auction is running.
// The two lines about the buyer's own result are written here; the rest is the same as for any visitor.
function watcher_outcome($auction) {
  $price = '£' . number_format($auction['current_cents'] / 100, 2);

  switch ($auction['outcome']) {
    case 'running':
      return null;
    case 'won':
      return ['Won', 'badge-success', 'You won it for ' . $price . '. It is under My Orders.'];
    case 'sold':
      return ['Sold', 'badge-secondary', 'Sold to another buyer for ' . $price . '.'];
    default:
      return finished_outcome($auction['status'], $auction['current_cents'] / 100, $auction['bid_count']);
  }
}

// rating_stars:
// A rating from 1 to 5 as filled and empty stars, with the number in words for screen readers.
function rating_stars($stars) {
  $stars = max(1, min(5, (int) $stars));
  return '<span aria-hidden="true">' . str_repeat('★', $stars) . str_repeat('☆', 5 - $stars) . '</span>'
    . '<span class="sr-only">' . $stars . ' out of 5 stars</span>';
}

// photo_url:
// The address of a stored item photo. $photo_file is the file name kept in Auction.photoFile.
function photo_url($photo_file)
{
  return 'photo.php?f=' . rawurlencode($photo_file);
}

// print_listing_li:
// This function prints an HTML <li> element containing an auction listing
// $outcome is optional: [badge text, badge class, note], shown under the description.
// $category is optional: the category name, shown under the title.
// $buy_now is optional: the buy-now price of a running auction in pounds, shown under the time remaining.
// $photo is optional: the file name of the item's photo, shown small at the start of the row.
function print_listing_li($item_id, $title, $desc, $price, $num_bids, $end_time, $outcome = null, $category = null, $buy_now = null, $photo = null)
{
  // Escape user content at output, after truncating complete UTF-8 characters.
  $safe_id = (int) $item_id;
  $safe_title = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  if (mb_strlen($desc, 'UTF-8') > 250) {
    $desc_shortened = mb_substr($desc, 0, 250, 'UTF-8') . '...';
  }
  else {
    $desc_shortened = $desc;
  }
  
  $safe_description = htmlspecialchars($desc_shortened, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

  // Fix language of bid vs. bids
  if ($num_bids == 1) {
    $bid = ' bid';
  }
  else {
    $bid = ' bids';
  }
  
  // Calculate time to auction end
  $now = new DateTime();
  if ($now > $end_time) {
    $time_remaining = 'This auction has ended';
  }
  else {
    // Get interval:
    $time_to_end = date_diff($now, $end_time);
    $time_remaining = display_time_remaining($time_to_end) . ' remaining';
  }
  
  // Optional outcome line (used by the seller's own list and the buyer's watchlist)
  $outcome_html = '';
  if (is_array($outcome)) {
    // A cancelled auction keeps its end time, so say that it was cancelled, not how long remains.
    if ($outcome[0] === 'Cancelled') {
      $time_remaining = 'This auction was cancelled';
    }
    // Any other outcome except Running means the auction is over, whatever its end time says.
    else if ($outcome[0] !== 'Running') {
      $time_remaining = 'This auction has ended';
    }
    $outcome_html = '<div class="mt-2"><span class="badge ' . htmlspecialchars($outcome[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
      . htmlspecialchars($outcome[0], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span> '
      . htmlspecialchars($outcome[2], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</div>';
  }

  // Optional category line (used by the Browse list)
  $category_html = '';
  if (is_string($category) && $category !== '') {
    $category_html = '<div class="small text-muted mb-1">Category: <span class="category-name">' . htmlspecialchars($category, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span></div>';
  }

  // Optional buy-now line (running auctions that have a buy-now price)
  $buy_now_html = '';
  if ($buy_now !== null && $buy_now !== '') {
    $buy_now_html = '<br/><span class="small text-success">Buy now £' . number_format((float) $buy_now, 2) . '</span>';
  }

  // A small photo at the start of the row, or a grey box when the seller gave none. The title next to it
  // is the link that is read out and reached with the keyboard, so this one is kept out of both.
  if (is_string($photo) && $photo !== '') {
    $thumb_html = '<img src="' . htmlspecialchars(photo_url($photo), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" alt="" loading="lazy">';
  }
  else {
    $thumb_html = '<span class="small">No photo</span>';
  }

  // Print HTML
  echo('
    <li class="list-group-item d-flex justify-content-between listing-row">
    <a class="listing-thumb mr-3" href="listing.php?item_id=' . $safe_id . '" tabindex="-1" aria-hidden="true">' . $thumb_html . '</a>
    <div class="p-2 mr-5 flex-grow-1 listing-text"><h5><a href="listing.php?item_id=' . $safe_id . '">' . $safe_title . '</a></h5>' . $category_html . '<div class="listing-description">' . $safe_description . '</div>' . $outcome_html . '</div>
    <div class="text-center text-nowrap listing-price"><span style="font-size: 1.5em">£' . number_format($price, 2) . '</span><br/>' . $num_bids . $bid . '<br/>' . $time_remaining . $buy_now_html . '</div>
  </li>'
  );
}

// start_user_session:
// Marks the current session as signed in. Login and registration both call
// this, so a new account gets exactly the same session values as a login.
// The session ID and the form token are replaced, so that values handed out
// before signing in cannot be reused afterwards.
function start_user_session($userID, $firstName, $isBuyer, $isSeller) {
  session_regenerate_id(true);
  $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

  unset($_SESSION['bid_csrf'], $_SESSION['bid_feedback']);

  $_SESSION['logged_in'] = true;
  $_SESSION['userID'] = (int) $userID;
  $_SESSION['username'] = $firstName;
  $_SESSION['is_buyer'] = (bool) $isBuyer;
  $_SESSION['is_seller'] = (bool) $isSeller;

  $_SESSION['account_type'] = $isSeller ? 'seller' : 'buyer';
}

?>