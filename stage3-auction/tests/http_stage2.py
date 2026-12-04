"""Exercise real PHP pages against an isolated temporary SQLite database."""
import http.cookiejar
import os
from pathlib import Path
import re
import socket
import sqlite3
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
from html.parser import HTMLParser

ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get('PHP_BIN', 'php')


def browser():
    return urllib.request.build_opener(
        urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar())
    )


def csrf_token(page, action, field='csrf_token'):
    """Select a specific form: account/watch tokens and bid tokens are distinct."""
    class Parser(HTMLParser):
        def __init__(self):
            super().__init__()
            self.in_form = False
            self.token = None

        def handle_starttag(self, tag, attrs):
            attrs = dict(attrs)
            if tag == 'form':
                self.in_form = attrs.get('action') == action
            elif tag == 'input' and self.in_form and attrs.get('name') == field:
                self.token = attrs.get('value')

        def handle_endtag(self, tag):
            if tag == 'form':
                self.in_form = False

    parser = Parser()
    parser.feed(page)
    assert isinstance(parser.token, str) and re.fullmatch(r'[0-9a-f]{64}', parser.token), (action, field)
    return parser.token


def run(url, database):
    passed = 0

    def done(name):
        nonlocal passed
        passed += 1
        print('PASS ' + name)

    def request(session, path, fields=None, expected=200):
        body = urllib.parse.urlencode(fields).encode() if fields is not None else None
        try:
            response = session.open(f'{url}/{path}', body, timeout=10)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            page = response.read().decode()
            assert response.code == expected, (path, response.code, page)
            return page

    def login(email, first_page='browse.php'):
        session = browser()
        initial = request(session, first_page)
        token = csrf_token(initial, 'login_result.php')
        credentials = {'email': email, 'password': 'DemoPass!2026'}
        request(session, 'login_result.php', credentials, expected=403)
        request(session, 'login_result.php', credentials | {'csrf_token[]': token}, expected=403)
        result = request(session, 'login_result.php', credentials | {'csrf_token': token})
        assert 'Login successful!' in result
        new_token = csrf_token(request(session, 'browse.php'), 'logout.php')
        assert new_token != token, 'Login must rotate the account CSRF token'
        return session

    # A first-time visitor can log in from a page that already started its session.
    buyer = login('buyer@example.test', 'listing.php?item_id=1')
    seller = login('seller@example.test')
    rival = login('rival@example.test')
    both = login('both@example.test')
    guest = browser()
    done('login CSRF rejection, token rotation, and direct-detail entry')

    dual_nav = request(both, 'browse.php')
    for target in ['mybids.php', 'mywatchlist.php', 'recommendations.php', 'mylistings.php', 'create_auction.php', 'myorders.php']:
        assert f'href="{target}"' in dual_nav, target
    done('dual-role navigation and order link')
    assert 'Bootstrap' in request(guest, 'css/bootstrap.min.css')
    request(guest, 'css/custom.css')
    assert 'Bootstrap' in request(guest, 'js/bootstrap.bundle.min.js')
    done('bundled presentation assets')

    with sqlite3.connect(database) as db:
        scalar = lambda sql, args=(): db.execute(sql, args).fetchone()[0]
        buyer_id = scalar("SELECT userID FROM User WHERE email='buyer@example.test'")
        rival_id = scalar("SELECT userID FROM User WHERE email='rival@example.test'")
        listing = 'listing.php?item_id=1'
        assert scalar('SELECT COUNT(*) FROM Bid WHERE auctionID=1') == 2
        assert 'action="place_bid.php"' not in request(seller, listing)
        assert 'action="watchlist_action.php"' not in request(seller, listing)
        guest_fragment = request(guest, listing + '&refresh=1')
        assert 'action="watchlist_action.php"' not in guest_fragment
        assert 'action="cancel_auction.php"' not in guest_fragment
        # The item details are in the part of the page that loads once, not in the refreshed part.
        assert '$_SESSION' not in guest_fragment
        assert not any(label in guest_fragment for label in ('Category:', 'Seller:', 'Condition:'))
        detail_page = request(guest, listing)
        sports_id = scalar("SELECT categoryID FROM Category WHERE name='Sports'")
        assert f'<strong>Category:</strong> <a href="browse.php?cat={sports_id}">Sports</a>' in detail_page
        assert 'City bicycle' in request(guest, f'browse.php?cat={sports_id}')
        # The seller's name is followed by the average of their ratings; the demo starts with one rating of 4.
        seller_line = lambda page: re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', re.search(r'<strong>Seller:</strong>.*?</li>', page, re.S).group(0))).strip()
        assert seller_line(detail_page) == 'Seller: Alex R · ★ 4.0 out of 5 (1 rating)'
        assert seller_line(request(seller, listing)) == 'Seller: Alex R (you) · ★ 4.0 out of 5 (1 rating)'
        assert '<strong>Condition:</strong> Used — good' in detail_page
        lamp_page = request(guest, 'listing.php?item_id=3')
        assert '>Home &amp; Garden</a>' in lamp_page and seller_line(lamp_page) == 'Seller: OakAndVinyl C · no ratings yet'
        done('detail form permissions and clean polling fragment')

        # The demo has 13 running auctions: ten on the first Browse page and three on the second.
        first_page = request(guest, 'browse.php')
        second_page = request(guest, 'browse.php?page=2')
        assert first_page.count('<li class="list-group-item') == 10 and 'page=2' in first_page
        assert second_page.count('<li class="list-group-item') == 3
        assert 'Completed demo' not in first_page + second_page and 'Cancelled demo' not in first_page + second_page
        for category_id in range(1, 6):
            assert request(guest, f'browse.php?cat={category_id}').count('<li class="list-group-item') >= 2, category_id
        done('demo data fills two Browse pages and gives every category at least two auctions')
        buyer_bids = request(buyer, 'mybids.php')
        assert buyer_bids.count('>Winning<') == 1 and buyer_bids.count('>Outbid<') == 2
        assert buyer_bids.count('>Won<') == 1 and buyer_bids.count('>Not sold<') == 1
        assert 'Bid £47.00 or more to lead.' in buyer_bids  # Mechanical keyboard, highest bid £46
        assert '>Lost<' in request(both, 'mybids.php')  # desk organiser
        assert '>Completed<' in request(rival, 'myorders.php') and '>Awaiting payment<' in request(buyer, 'myorders.php')
        done('demo data shows every bid standing and both order states')

        recommendation = request(buyer, 'recommendations.php')
        assert 'Compact film camera' in recommendation and 'Noise-cancelling headphones' in recommendation
        # The racket is a category-only match. The keyboard is left out because the buyer has bid on it.
        assert 'Tennis racket' in recommendation and 'Mechanical keyboard' not in recommendation
        request(seller, 'recommendations.php', expected=403)
        done('collaborative recommendation rendering and seller restriction')

        # Browse rows name their category, and "Finished auctions" lists ended auctions with how each one ended.
        def browse_row(page, title):
            start = page.index(title)
            return page[start:page.index('</li>', start)]
        running = request(guest, 'browse.php?order_by=date')
        assert 'Category: Sports' in browse_row(running, 'City bicycle') and 'badge' not in browse_row(running, 'City bicycle')
        assert 'Completed demo' not in running and 'Cancelled demo' not in running
        assert '<option value="running" selected>' in running
        finished = request(guest, 'browse.php?show=finished')
        assert '<option value="finished" selected>' in finished and 'City bicycle' not in finished
        assert finished.count('<li class="list-group-item') == 5
        assert '<span class="badge badge-success">Sold</span> Sold for £35.00.' in browse_row(finished, 'Completed demo: reading chair')
        assert 'Category: Home &amp; Garden' in browse_row(finished, 'Completed demo: reading chair')
        assert '<span class="badge badge-secondary">Not sold</span> No bids.' in browse_row(finished, 'Completed demo: antique print')
        assert '<span class="badge badge-secondary">Not sold</span> The reserve price was not met.' in browse_row(finished, 'Completed demo: record player')
        stove = browse_row(finished, 'Cancelled demo: camping stove')
        assert '<span class="badge badge-secondary">Cancelled</span>' in stove and 'This auction was cancelled' in stove
        # The record player's £60 reserve is not shown, and the page links keep the choice.
        assert '£60.00' not in finished and 'show=finished&amp;page=1' in finished
        electronics_id = scalar("SELECT categoryID FROM Category WHERE name='Electronics'")
        finished_electronics = request(guest, f'browse.php?show=finished&cat={electronics_id}')
        assert 'Completed demo: record player' in finished_electronics and 'Completed demo: reading chair' not in finished_electronics
        finished_search = request(guest, 'browse.php?show=finished&keyword=stove')
        assert finished_search.count('<li class="list-group-item') == 1 and 'Cancelled demo: camping stove' in finished_search
        assert 'City bicycle' in request(guest, 'browse.php?show=anything&keyword=bicycle')
        done('browse rows show their category, and finished auctions can be listed with their outcome')

        # The initial buyer watches the bicycle and camera, and four finished auctions. Rival watches none of them.
        watch_page = request(buyer, 'mywatchlist.php')
        assert 'Compact film camera' in watch_page and 'Oak desk lamp' not in watch_page
        # The bicycle ends a day before the camera, so it is listed first.
        assert watch_page.index('City bicycle') < watch_page.index('Compact film camera')
        assert 'Compact film camera' not in request(rival, 'mywatchlist.php')
        request(seller, 'mywatchlist.php', expected=403)
        request(guest, 'mywatchlist.php', expected=403)
        done('watchlist rendering, isolation and roles')

        # Each finished auction on the watchlist shows a badge and a note; a running one shows neither.
        def row(page, title):
            start = page.index(title)
            return page[start:page.index('</li>', start)]
        assert 'badge' not in row(watch_page, 'City bicycle') and 'remaining' in row(watch_page, 'City bicycle')
        assert watch_page.index('Compact film camera') < watch_page.index('Completed demo: reading chair')
        assert '<span class="badge badge-success">Won</span> You won it for £35.00. It is under My Orders.' in row(watch_page, 'Completed demo: reading chair')
        assert '<span class="badge badge-secondary">Sold</span> Sold to another buyer for £24.00.' in row(watch_page, 'Completed demo: desk organiser')
        assert '<span class="badge badge-secondary">Not sold</span> The reserve price was not met.' in row(watch_page, 'Completed demo: record player')
        stove_row = row(watch_page, 'Cancelled demo: camping stove')
        assert '<span class="badge badge-secondary">Cancelled</span> The seller cancelled this auction.' in stove_row
        assert 'This auction was cancelled' in stove_row and 'remaining' not in stove_row
        # The record player's £60 reserve stays hidden from the watcher.
        assert '£60.00' not in watch_page
        # Watching before the auction finished brought the buyer a notification for each of these two.
        buyer_notices = request(buyer, 'notifications.php')
        assert 'Completed demo: desk organiser sold for £24.00.' in buyer_notices
        assert 'Cancelled demo: camping stove was cancelled by its seller.' in buyer_notices
        # The seller's own list says the same about a cancelled auction.
        own_stove = row(request(both, 'mylistings.php'), 'Cancelled demo: camping stove')
        assert 'This auction was cancelled' in own_stove and 'remaining' not in own_stove
        done('watchlist shows the outcome of finished auctions without the reserve price')

        watch_token = csrf_token(request(buyer, 'listing.php?item_id=2'), 'watchlist_action.php')
        watch = {'auction_id': 2, 'action': 'unwatch', 'csrf_token': watch_token}
        request(guest, 'watchlist_action.php', watch, expected=403)
        request(buyer, 'watchlist_action.php', watch | {'csrf_token': ''}, expected=403)
        request(buyer, 'watchlist_action.php', watch | {'auction_id': 'bad'}, expected=400)
        request(buyer, 'watchlist_action.php', watch | {'action': 'delete'}, expected=400)
        request(buyer, 'watchlist_action.php', expected=405)
        done('watch endpoint rejects guest, CSRF, invalid ID/action and GET')
        page = request(buyer, 'watchlist_action.php', watch)
        assert 'Add to watchlist' in page
        assert scalar('SELECT COUNT(*) FROM WatchlistEntry WHERE buyerID=? AND auctionID=2', (buyer_id,)) == 0
        assert 'Compact film camera' not in request(buyer, 'mywatchlist.php')
        request(buyer, 'watchlist_action.php', watch | {'action': 'watch'})
        request(buyer, 'watchlist_action.php', watch | {'action': 'watch'})
        assert scalar('SELECT COUNT(*) FROM WatchlistEntry WHERE buyerID=? AND auctionID=2', (buyer_id,)) == 1
        assert 'Remove from watchlist' in request(buyer, 'listing.php?item_id=2')
        done('watch/unwatch persistence and duplicate prevention')
        seller_token = csrf_token(request(seller, 'browse.php'), 'logout.php')
        request(seller, 'watchlist_action.php', watch | {'csrf_token': seller_token, 'action': 'watch'}, expected=422)
        both_token = csrf_token(request(both, 'browse.php'), 'logout.php')
        request(both, 'watchlist_action.php', watch | {'auction_id': 3, 'csrf_token': both_token, 'action': 'watch'}, expected=422)
        done('watch service rejects seller-only and own-auction requests')

        assert 'Completed demo: reading chair' in request(buyer, 'myorders.php')
        assert 'Completed demo: reading chair' in request(seller, 'myorders.php')
        assert 'Completed demo: reading chair' not in request(rival, 'myorders.php')
        request(guest, 'myorders.php', expected=403)
        done('order rendering, buyer/seller access and privacy')

        # Register through the real form, and verify rejected submissions do not insert.
        registration_session = browser()
        reg_token = csrf_token(request(registration_session, 'register.php'), 'process_registration.php')
        reg = {'firstName': '<b>Test</b>', 'lastName': 'Buyer', 'email': 'http-new@example.test',
               'password': 'Http-Password-2026!', 'passwordConfirmation': 'Http-Password-2026!', 'accountType': 'buyer'}
        users_before = scalar('SELECT COUNT(*) FROM User')
        request(registration_session, 'process_registration.php', reg, expected=403)
        assert scalar('SELECT COUNT(*) FROM User') == users_before
        assert 'Registration successful!' in request(registration_session, 'process_registration.php', reg | {'csrf_token': reg_token})
        assert scalar('SELECT COUNT(*) FROM User') == users_before + 1
        done('registration CSRF and valid account persistence')

        create_token = csrf_token(request(seller, 'create_auction.php'), 'create_auction_result.php')
        item_title = '<b>HTTP listing</b>'
        create = {'auctionTitle': item_title, 'auctionDetails': "A listing with <script>alert('x')</script> in the description.",
                  'auctionCondition': '<i>Used</i>', 'auctionCategory': 1, 'auctionStartPrice': '10.00',
                  'auctionBidIncrement': '1.00', 'auctionReservePrice': '',
                  'auctionEndDate': time.strftime('%Y-%m-%dT%H:%M', time.gmtime(time.time() + 3600))}
        auctions_before = scalar('SELECT COUNT(*) FROM Auction')
        request(seller, 'create_auction_result.php', create, expected=403)
        assert scalar('SELECT COUNT(*) FROM Auction') == auctions_before
        assert 'Auction successfully created!' in request(seller, 'create_auction_result.php', create | {'csrf_token': create_token})
        new_id = scalar('SELECT auctionID FROM Auction WHERE title=?', (item_title,))
        assert scalar('SELECT reservePrice IS NULL FROM Auction WHERE auctionID=?', (new_id,)) == 1
        done('creation CSRF, valid listing and nullable reserve')
        for page in [request(guest, 'browse.php'), request(seller, 'mylistings.php'), request(guest, f'listing.php?item_id={new_id}')]:
            assert '&lt;b&gt;HTTP listing&lt;/b&gt;' in page
            assert '<b>HTTP listing</b>' not in page
            assert "<script>alert('x')</script>" not in page
        detail = request(guest, f'listing.php?item_id={new_id}')
        assert '<strong>Condition:</strong> &lt;i&gt;Used&lt;/i&gt;' in detail and '<i>Used</i>' not in detail
        assert '<strong>Condition:</strong> Used — like new' in request(guest, 'listing.php?item_id=9')  # demo keyboard
        done('stored HTML is escaped in browse, seller list and detail')
        seller_list = request(seller, 'mylistings.php')
        assert 'Highest bid is below the reserve of £65.00.' in seller_list  # City bicycle, highest bid £51
        assert 'Reserve of £30.00 met.' in seller_list  # Compact film camera
        assert 'No bids yet.' in seller_list  # Database book collection
        assert '>Sold</span> To PixelFox B for £35.00. Payment awaited.' in seller_list
        assert '>Not sold</span> No bids.' in seller_list and '>Cancelled<' not in seller_list
        assert 'To Taylor S for £24.00. Payment received.' in seller_list  # desk organiser, already paid
        assert 'The highest bid of £45.00 was below the reserve of £60.00.' in seller_list  # record player
        assert 'Reserve of £45.00 met.' in seller_list  # Mechanical keyboard, highest bid £46
        both_list = request(both, 'mylistings.php')
        assert 'Reserve of £15.00 met.' in both_list and 'City bicycle' not in both_list
        assert '>Cancelled<' in both_list  # camping stove
        assert 'My listings' not in request(buyer, 'mylistings.php')
        done('seller list shows running, sold and unsold outcomes for the seller\'s own auctions only')

        # The seller corrects the new listing before anyone bids. The form shows the stored values, escaped.
        assert f'href="edit_auction.php?item_id={new_id}"' in request(seller, f'listing.php?item_id={new_id}')
        assert 'edit_auction.php' not in request(guest, f'listing.php?item_id={new_id}')
        assert 'edit_auction.php' not in request(seller, listing)  # City bicycle already has bids
        edit_page = request(seller, f'edit_auction.php?item_id={new_id}')
        assert 'value="&lt;b&gt;HTTP listing&lt;/b&gt;"' in edit_page and 'value="&lt;i&gt;Used&lt;/i&gt;"' in edit_page
        assert "<script>alert('x')</script>" not in edit_page and '<option value="1" selected>' in edit_page
        books_cat = scalar("SELECT categoryID FROM Category WHERE name='Books'")
        edit = {'auction_id': new_id, 'csrf_token': csrf_token(edit_page, 'edit_auction.php'), 'auctionTitle': 'HTTP listing, corrected',
                'auctionDetails': 'A corrected description of the listing.', 'auctionCondition': '', 'auctionCategory': books_cat}
        request(guest, 'edit_auction.php', edit, expected=403)
        request(buyer, f'edit_auction.php?item_id={new_id}', expected=403)  # a buyer-only account
        request(both, f'edit_auction.php?item_id={new_id}', expected=403)  # another seller
        request(both, 'edit_auction.php', edit | {'csrf_token': both_token}, expected=422)
        request(seller, 'edit_auction.php', edit | {'csrf_token': ''}, expected=403)
        request(seller, 'edit_auction.php', edit | {'auction_id': 'bad'}, expected=400)
        request(seller, 'edit_auction.php?item_id=bad', expected=400)
        request(seller, 'edit_auction.php?item_id=999999', expected=404)
        request(seller, 'edit_auction.php', {k: v for k, v in edit.items() if k != 'auctionTitle'} | {'auctionTitle[]': 'x'}, expected=400)
        assert 'Title must contain' in request(seller, 'edit_auction.php', edit | {'auctionTitle': 'ab'}, expected=422)
        request(seller, 'edit_auction.php', edit | {'auctionCategory': 999999}, expected=422)
        request(seller, 'edit_auction.php', edit | {'auction_id': 1}, expected=422)  # City bicycle has bids
        request(seller, 'edit_auction.php?item_id=1', expected=422)
        unchanged = db.execute('SELECT title, itemCondition, categoryID, startingPrice, endsAt FROM Auction WHERE auctionID=?', (new_id,)).fetchone()
        assert tuple(unchanged)[:3] == (item_title, '<i>Used</i>', 1)
        done('edit endpoint checks role, ownership, token, ID, field types, values and existing bids')
        edited = request(seller, 'edit_auction.php', edit)  # redirects to the listing
        assert '<h1>HTTP listing, corrected</h1>' in edited and 'A corrected description of the listing.' in edited
        assert f'<a href="browse.php?cat={books_cat}">Books</a>' in edited and 'Condition:' not in edited
        saved = db.execute('SELECT title, itemCondition, categoryID, startingPrice, endsAt, status FROM Auction WHERE auctionID=?', (new_id,)).fetchone()
        assert tuple(saved) == ('HTTP listing, corrected', None, books_cat) + tuple(unchanged)[3:] + ('open',)
        assert 'HTTP listing, corrected' in request(guest, f'browse.php?cat={books_cat}')
        done('an edit before the first bid is saved and leaves the prices and end time alone')

        cancel_page = request(seller, f'listing.php?item_id={new_id}')
        cancel_token = csrf_token(cancel_page, 'cancel_auction.php')
        cancel = {'auction_id': new_id, 'csrf_token': cancel_token}
        request(seller, 'cancel_auction.php', expected=405)
        request(guest, 'cancel_auction.php', cancel, expected=403)
        request(seller, 'cancel_auction.php', cancel | {'csrf_token': ''}, expected=403)
        request(seller, 'cancel_auction.php', cancel | {'auction_id': 'bad'}, expected=400)
        request(both, 'cancel_auction.php', cancel | {'csrf_token': both_token}, expected=422)
        request(seller, 'cancel_auction.php', cancel | {'auction_id': 1}, expected=422)
        done('cancel endpoint checks method, token, ID, ownership and existing bids')
        assert 'Auction cancelled.' in request(seller, 'cancel_auction.php', cancel)
        assert scalar('SELECT status FROM Auction WHERE auctionID=?', (new_id,)) == 'cancelled'
        assert scalar('SELECT COUNT(*) FROM SaleOrder WHERE auctionID=?', (new_id,)) == 0
        assert '>Cancelled<' in request(seller, 'mylistings.php')
        done('unbid auction cancellation persists without creating an order')

        # A listing whose only bid stays under its reserve must end as not sold.
        reserve_title = 'HTTP reserve listing'
        assert 'Auction successfully created!' in request(seller, 'create_auction_result.php', create | {
            'csrf_token': create_token, 'auctionTitle': reserve_title, 'auctionReservePrice': '50.00', 'auctionCondition': ''})
        reserve_id = scalar('SELECT auctionID FROM Auction WHERE title=?', (reserve_title,))
        reserve_page = request(rival, f'listing.php?item_id={reserve_id}')
        assert scalar('SELECT itemCondition IS NULL FROM Auction WHERE auctionID=?', (reserve_id,)) == 1
        assert 'Condition:' not in reserve_page
        low_bid = {'auction_id': reserve_id, 'amount': '10.00', 'csrf': csrf_token(reserve_page, 'place_bid.php', 'csrf')}
        assert 'Your bid was placed.' in request(rival, 'place_bid.php', low_bid)
        assert 'Highest bid is below the reserve of £50.00.' in request(seller, 'mylistings.php')
        db.execute("UPDATE Auction SET startsAt=datetime('now', '-2 hours'), endsAt=datetime('now', '-1 minute') WHERE auctionID=?", (reserve_id,))
        db.commit()
        # Opening the seller list closes the due auction before showing it.
        assert 'The highest bid of £10.00 was below the reserve of £50.00.' in request(seller, 'mylistings.php')
        assert scalar('SELECT status FROM Auction WHERE auctionID=?', (reserve_id,)) == 'unsold'
        assert scalar('SELECT COUNT(*) FROM SaleOrder WHERE auctionID=?', (reserve_id,)) == 0
        assert '>Not sold<' in request(rival, 'mybids.php')
        done('a bid below the reserve ends as not sold on the seller list and in My Bids')

        assert '>Outbid<' not in request(rival, 'mybids.php')
        initial = request(rival, listing + '&refresh=1')
        assert '£51.00' in initial and '<!doctype' not in initial
        bid_token = csrf_token(request(buyer, listing), 'place_bid.php', 'csrf')
        bid = {'auction_id': 1, 'amount': '66.00', 'csrf': bid_token}
        request(guest, 'place_bid.php', bid, expected=403)
        request(buyer, 'place_bid.php', bid | {'csrf': ''}, expected=403)
        request(buyer, 'place_bid.php', {'auction_id': 1, 'amount[]': '66', 'csrf': bid_token}, expected=400)
        for amount in ['hello', '-1.00', '66.001', '1e2']:
            assert 'Enter a positive price with at most two decimal places.' in request(buyer, 'place_bid.php', bid | {'amount': amount})
        assert 'Bid at least £52.00' in request(buyer, 'place_bid.php', bid | {'amount': '51.99'})
        assert scalar('SELECT COUNT(*) FROM Bid WHERE auctionID=1') == 2
        done('bid token, parameter types and monetary validation')
        assert 'Your bid was placed.' in request(buyer, 'place_bid.php', bid)
        changed = request(rival, listing + '&refresh=1')
        assert '£66.00' in changed and 'Minimum £67.00' in changed
        assert '£66.00' in request(buyer, 'mybids.php')
        rival_bids = request(rival, 'mybids.php')
        assert '>Outbid<' in rival_bids and 'Bid £67.00 or more to lead.' in rival_bids
        seller_list = request(seller, 'mylistings.php')
        assert '£66.00' in seller_list and 'Reserve of £65.00 met.' in seller_list
        assert '£66.00' in request(guest, 'browse.php?order_by=pricehigh')
        done('accepted bid, independent-session polling and consistent prices')

        # The navigation bar shows the number of unread notifications; with none, the link has no number.
        def nav_count(session, path='browse.php'):
            match = re.search(r'href="notifications\.php">Notifications(?: <span class="badge badge-primary">(\d+)<span class="sr-only"> unread</span></span>)?</a>', request(session, path))
            assert match, path
            return int(match.group(1) or 0)
        unread = lambda user_id: scalar('SELECT COUNT(*) FROM notifications WHERE user_id=? AND read_at IS NULL', (user_id,))
        buyer_unread = unread(buyer_id)
        assert buyer_unread > 0
        # Every page with the navigation bar shows it, including the registration page, which does not use the database itself.
        for path in ('browse.php', listing, 'mybids.php', 'notifications.php', 'register.php'):
            assert nav_count(buyer, path) == buyer_unread, path
        seller_id = scalar("SELECT userID FROM User WHERE email='seller@example.test'")
        assert nav_count(rival) == unread(rival_id) and nav_count(seller) == unread(seller_id)
        assert 'notifications.php' not in request(guest, 'browse.php')

        # Marking read must retain all notices/outbox rows and not affect another user.
        notices_page = request(buyer, 'notifications.php')
        notice_token = csrf_token(notices_page, 'notifications.php')
        notice = {'action': 'mark_all_read', 'csrf_token': notice_token}
        counts_before = (scalar('SELECT COUNT(*) FROM notifications'), scalar('SELECT COUNT(*) FROM email_outbox'))
        assert scalar('SELECT COUNT(*) FROM notifications WHERE user_id=? AND read_at IS NULL', (buyer_id,)) > 0
        rival_unread = scalar('SELECT COUNT(*) FROM notifications WHERE user_id=? AND read_at IS NULL', (rival_id,))
        request(buyer, 'notifications.php', notice | {'csrf_token': ''}, expected=403)
        request(buyer, 'notifications.php', notice | {'action': 'delete'}, expected=400)
        read_page = request(buyer, 'notifications.php', notice)
        assert 'Unread</span>' not in read_page
        assert scalar('SELECT COUNT(*) FROM notifications WHERE user_id=? AND read_at IS NULL', (buyer_id,)) == 0
        assert scalar('SELECT COUNT(*) FROM notifications WHERE user_id=? AND read_at IS NULL', (rival_id,)) == rival_unread
        assert counts_before == (scalar('SELECT COUNT(*) FROM notifications'), scalar('SELECT COUNT(*) FROM email_outbox'))
        done('mark-read token, validation, ownership and retained history/outbox')
        assert nav_count(buyer) == 0 and nav_count(buyer, 'notifications.php') == 0
        assert nav_count(rival) == rival_unread
        done('navigation bar shows the unread notification count, and clears it when notifications are marked read')

        db.execute("UPDATE Auction SET endsAt=datetime('now', '-1 minute') WHERE auctionID=1")
        db.commit()
        assert 'Sold to' in request(guest, listing + '&refresh=1')
        assert 'You won! City bicycle sold for £66.00.' in request(buyer, 'notifications.php')
        # The new notification brings the number back in the buyer's navigation bar.
        assert nav_count(buyer) == unread(buyer_id) == 1
        assert 'Your auction City bicycle sold for £66.00' in request(seller, 'notifications.php')
        assert 'You won! City bicycle' not in request(rival, 'notifications.php')
        assert 'This auction has ended.' in request(buyer, 'place_bid.php', bid | {'amount': '67.00'})
        assert scalar('SELECT COUNT(*) FROM Bid WHERE auctionID=1') == 3
        assert scalar('SELECT COUNT(*) FROM SaleOrder WHERE auctionID=1') == 1
        done('expiry, sold outcome, private notifications and late-bid rejection')
        assert 'City bicycle' in request(buyer, 'myorders.php')
        assert 'City bicycle' in request(seller, 'myorders.php')
        assert 'City bicycle' not in request(rival, 'myorders.php')
        request(guest, listing + '&refresh=1')
        assert scalar('SELECT COUNT(*) FROM SaleOrder WHERE auctionID=1') == 1
        done('newly settled orders and repeat-settlement idempotency')
        # The buyer now has two wins: the demo reading chair and the bicycle.
        assert request(buyer, 'mybids.php').count('>Won<') == 2
        lost_page = request(rival, 'mybids.php')
        assert '>Lost<' in lost_page and '>Outbid<' not in lost_page
        done('My Bids standings: outbid while running, then won and lost')

        # Two orders exist now: the demo reading chair and the bicycle, both sold by the seller to the buyer.
        seller_orders = request(seller, 'myorders.php')
        assert seller_orders.count('Mark as paid') == 2 and 'buyer@example.test' in seller_orders
        buyer_orders = request(buyer, 'myorders.php')
        assert 'Mark as paid' not in buyer_orders and 'seller@example.test' in buyer_orders
        assert 'buyer@example.test' not in request(rival, 'myorders.php')
        order_id = scalar('SELECT orderID FROM SaleOrder WHERE auctionID=1')
        paid = {'action': 'mark_paid', 'order_id': order_id, 'csrf_token': csrf_token(seller_orders, 'myorders.php')}
        request(guest, 'myorders.php', paid, expected=403)
        request(seller, 'myorders.php', paid | {'csrf_token': ''}, expected=403)
        request(seller, 'myorders.php', paid | {'action': 'delete'}, expected=400)
        request(seller, 'myorders.php', paid | {'order_id': 'abc'}, expected=400)
        buyer_token = csrf_token(buyer_orders, 'logout.php')
        assert 'requires a seller account' in request(buyer, 'myorders.php', paid | {'csrf_token': buyer_token}, expected=422)
        both_token = csrf_token(request(both, 'myorders.php'), 'logout.php')
        assert 'Order not found.' in request(both, 'myorders.php', paid | {'csrf_token': both_token}, expected=422)
        assert scalar('SELECT status FROM SaleOrder WHERE auctionID=1') == 'awaiting_payment'
        done('order contact details stay private and only the seller may mark an order paid')
        assert scalar('SELECT completedAt FROM SaleOrder WHERE auctionID=1') is None
        confirmed = request(seller, 'myorders.php', paid)
        assert 'Order marked as paid.' in confirmed and confirmed.count('Mark as paid') == 1 and '>Completed<' in confirmed
        assert scalar('SELECT status FROM SaleOrder WHERE auctionID=1') == 'completed'
        # The payment time is stored and shown to both parties; the unpaid order has none.
        paid_at = scalar('SELECT completedAt FROM SaleOrder WHERE auctionID=1')
        assert re.fullmatch(r'\d{4}-\d\d-\d\d \d\d:\d\d:\d\d', paid_at) and scalar('SELECT completedAt FROM SaleOrder WHERE auctionID=6') is None
        paid_text = 'Paid ' + time.strftime('%-d %b %H:%M', time.strptime(paid_at, '%Y-%m-%d %H:%M:%S'))
        assert paid_text in confirmed and paid_text in request(buyer, 'myorders.php')
        assert scalar('SELECT status FROM SaleOrder WHERE auctionID=6') == 'awaiting_payment'
        assert 'already completed' in request(seller, 'myorders.php', paid, expected=422)
        assert '>Completed<' in request(buyer, 'myorders.php')
        assert 'The seller confirmed your payment of £66.00 for City bicycle' in request(buyer, 'notifications.php')
        assert 'confirmed your payment of £66.00 for City bicycle' not in request(rival, 'notifications.php')
        seller_list = request(seller, 'mylistings.php')
        assert 'To PixelFox B for £66.00. Payment received.' in seller_list and 'To PixelFox B for £35.00. Payment awaited.' in seller_list
        done('seller marks an order paid once; buyer sees it completed and is notified')

        # Seller ratings. The demo starts with one: the rival's 4 stars for the paid desk organiser order.
        assert '★ 4.0 out of 5 (1 rating)' in request(guest, 'listing.php?item_id=1')
        assert 'no ratings yet' in request(guest, 'listing.php?item_id=3')  # Oak desk lamp, sold by the dual-role account
        rival_orders = request(rival, 'myorders.php')
        assert '4 out of 5 stars' in rival_orders and 'Well packed and posted the next day.' in rival_orders
        assert 'Rate seller' not in rival_orders
        buyer_orders = request(buyer, 'myorders.php')
        # Only the paid bicycle order can be rated; the reading chair is still awaiting payment.
        assert buyer_orders.count('Rate seller') == 1 and buyer_orders.count('After payment') == 1
        rate = {'action': 'rate', 'order_id': order_id, 'stars': '5', 'comment': 'As described <b>thanks</b>',
                'csrf_token': csrf_token(buyer_orders, 'myorders.php')}
        request(guest, 'myorders.php', rate, expected=403)
        request(buyer, 'myorders.php', rate | {'csrf_token': ''}, expected=403)
        for stars in ['0', '6', 'five', '4.5', '']:
            request(buyer, 'myorders.php', rate | {'stars': stars}, expected=400)
        no_comment = {key: value for key, value in rate.items() if key != 'comment'}
        request(buyer, 'myorders.php', no_comment | {'comment[]': 'x'}, expected=400)
        assert 'at most 500 characters' in request(buyer, 'myorders.php', rate | {'comment': 'x' * 501}, expected=422)
        unpaid_id = scalar('SELECT orderID FROM SaleOrder WHERE auctionID=6')
        assert 'once the order is completed' in request(buyer, 'myorders.php', rate | {'order_id': unpaid_id}, expected=422)
        rival_token = csrf_token(rival_orders, 'logout.php')
        assert 'Order not found.' in request(rival, 'myorders.php', rate | {'csrf_token': rival_token}, expected=422)
        seller_token = csrf_token(request(seller, 'myorders.php'), 'logout.php')
        assert 'requires a buyer account' in request(seller, 'myorders.php', rate | {'csrf_token': seller_token}, expected=422)
        assert scalar('SELECT COUNT(*) FROM Rating') == 1
        done('rating endpoint checks token, stars, comment, payment and that the order is the buyer\'s own')
        rated = request(buyer, 'myorders.php', rate)
        assert 'Your rating has been saved.' in rated and 'Rate seller' not in rated and '5 out of 5 stars' in rated
        assert 'As described &lt;b&gt;thanks&lt;/b&gt;' in rated and '<b>thanks</b>' not in rated
        assert db.execute('SELECT stars, comment FROM Rating WHERE orderID=?', (order_id,)).fetchone() == (5, 'As described <b>thanks</b>')
        assert 'already rated' in request(buyer, 'myorders.php', rate | {'stars': '1'}, expected=422)
        assert scalar('SELECT COUNT(*) FROM Rating') == 2 and scalar('SELECT stars FROM Rating WHERE orderID=?', (order_id,)) == 5
        seller_orders = request(seller, 'myorders.php')
        assert '5 out of 5 stars' in seller_orders and 'As described &lt;b&gt;thanks' in seller_orders and 'Not rated yet' not in seller_orders
        assert '★ 4.5 out of 5 (2 ratings)' in request(guest, 'listing.php?item_id=1')
        assert 'The buyer of City bicycle rated you 5 out of 5.' in request(seller, 'notifications.php')
        assert 'rated you 5 out of 5' not in request(rival, 'notifications.php')
        done('a buyer rates the seller of a paid order once; both see it and the listing page shows the new average')

        # Buy-now price. In the demo the tennis racket (£30.00) and the running shoes (£38.00), both Sports, have one.
        sports = request(guest, 'browse.php?cat=4')
        assert 'Buy now £30.00' in row(sports, 'Tennis racket') and 'Buy now £38.00' in row(sports, 'Trail running shoes, size 9')
        assert 'Buy now £' not in request(guest, 'browse.php?cat=1')
        assert 'name="auctionBuyNowPrice"' in request(seller, 'create_auction.php')
        # On the create form the price is optional; it must be above the starting price and not below the reserve.
        priced = create | {'csrf_token': create_token, 'auctionTitle': 'HTTP buy-now listing', 'auctionReservePrice': '15.00'}
        auctions_before = scalar('SELECT COUNT(*) FROM Auction')
        for price, message in [('10.00', 'higher than the starting price'), ('9.00', 'higher than the starting price'),
                               ('abc', 'higher than the starting price'), ('14.99', 'at least the reserve price')]:
            assert message in request(seller, 'create_auction_result.php', priced | {'auctionBuyNowPrice': price}), price
        assert scalar('SELECT COUNT(*) FROM Auction') == auctions_before
        assert 'Auction successfully created!' in request(seller, 'create_auction_result.php', priced | {'auctionBuyNowPrice': '40.00'})
        buy_id = scalar("SELECT auctionID FROM Auction WHERE title='HTTP buy-now listing'")
        assert scalar('SELECT buyNowPrice FROM Auction WHERE auctionID=?', (buy_id,)) == '40.00'
        assert scalar('SELECT buyNowPrice IS NULL FROM Auction WHERE auctionID=?', (new_id,)) == 1
        buy_listing = f'listing.php?item_id={buy_id}'
        guest_view = request(guest, buy_listing)
        assert 'Buy-now price: £40.00' in guest_view and 'action="buy_now.php"' not in guest_view
        seller_view = request(seller, buy_listing)
        assert 'Buy-now price: £40.00' in seller_view and 'action="buy_now.php"' not in seller_view
        assert 'Buy now £40.00' in row(request(seller, 'mylistings.php'), 'HTTP buy-now listing')
        rival_view = request(rival, buy_listing)
        assert 'Buy now for £40.00' in rival_view and 'Below £40.00' in rival_view and 'max="39.99"' in rival_view
        done('a buy-now price is validated on the create form and shown on Browse, the seller list and the listing page')

        buy_token = csrf_token(rival_view, 'buy_now.php', 'csrf')
        buy = {'auction_id': buy_id, 'csrf': buy_token}
        request(rival, 'buy_now.php', expected=405)
        request(guest, 'buy_now.php', buy, expected=403)
        request(seller, 'buy_now.php', buy, expected=403)  # a seller-only account never gets the token
        request(rival, 'buy_now.php', buy | {'csrf': ''}, expected=403)
        request(rival, 'buy_now.php', buy | {'auction_id': 'abc'}, expected=400)
        assert 'This auction has no buy-now price.' in request(rival, 'buy_now.php', buy | {'auction_id': 2})
        shoes_id = scalar("SELECT auctionID FROM Auction WHERE title='Trail running shoes, size 9'")
        both_token = csrf_token(request(both, buy_listing), 'buy_now.php', 'csrf')
        assert 'You cannot buy your own item.' in request(both, 'buy_now.php', {'auction_id': shoes_id, 'csrf': both_token})
        assert scalar("SELECT COUNT(*) FROM Auction WHERE status='sold' AND auctionID IN (?, ?, 2)", (buy_id, shoes_id)) == 0
        # Ordinary bids stay below the buy-now price.
        rival_bid = {'auction_id': buy_id, 'csrf': csrf_token(rival_view, 'place_bid.php', 'csrf')}
        for amount in ('40.00', '55.00'):
            assert 'Bids must stay below the buy-now price of £40.00.' in request(rival, 'place_bid.php', rival_bid | {'amount': amount})
        assert 'Your bid was placed.' in request(rival, 'place_bid.php', rival_bid | {'amount': '39.99'})
        # The next bid would be £40.99, past the buy-now price: the bid form is gone and only Buy now is left.
        only_buy = request(buyer, buy_listing)
        assert 'can only be bought now' in only_buy and 'action="place_bid.php"' not in only_buy and 'Buy now for £40.00' in only_buy
        assert scalar('SELECT COUNT(*) FROM Bid WHERE auctionID=?', (buy_id,)) == 1
        done('buy-now endpoint checks method, sign-in, token, ID, own items and auctions without a buy-now price; bids stay below the price')

        bought = request(buyer, 'buy_now.php', {'auction_id': buy_id, 'csrf': csrf_token(only_buy, 'buy_now.php', 'csrf')})
        assert 'You bought this item. It is under My Orders.' in bought
        assert re.search(r'Sold to PixelFox B\s+for £40\.00 with Buy now\.', bought)
        assert 'action="buy_now.php"' not in bought and 'Buy-now price:' not in bought and 'data-status="sold"' in bought
        assert scalar('SELECT status FROM Auction WHERE auctionID=?', (buy_id,)) == 'sold'
        # The auction ended at the sale, not at its planned end an hour later. (An auction bought in the
        # second it was created ends one second after its start, because the end must stay after the start.)
        assert scalar("SELECT endsAt <= datetime('now', '+1 second') FROM Auction WHERE auctionID=?", (buy_id,)) == 1
        assert scalar('SELECT COUNT(*) FROM Bid WHERE auctionID=?', (buy_id,)) == 2
        assert db.execute('SELECT b.buyerID, b.amount, o.status FROM SaleOrder o JOIN Bid b ON b.bidID=o.winningBidID WHERE o.auctionID=?',
                          (buy_id,)).fetchall() == [(buyer_id, '40.00', 'awaiting_payment')]
        # The rival still has the old page open: both of its buttons are refused now.
        assert 'This auction has ended.' in request(rival, 'buy_now.php', buy)
        assert 'This auction has ended.' in request(rival, 'place_bid.php', rival_bid | {'amount': '39.50'})
        assert scalar('SELECT COUNT(*) FROM SaleOrder WHERE auctionID=?', (buy_id,)) == 1
        assert scalar('SELECT COUNT(*) FROM Bid WHERE auctionID=?', (buy_id,)) == 2
        assert 'HTTP buy-now listing' in request(buyer, 'myorders.php') and 'HTTP buy-now listing' in request(seller, 'myorders.php')
        assert 'HTTP buy-now listing' not in request(rival, 'myorders.php')
        assert 'You bought it! HTTP buy-now listing sold for £40.00 with Buy now.' in request(buyer, 'notifications.php')
        assert 'Your auction HTTP buy-now listing sold for £40.00 with Buy now.' in request(seller, 'notifications.php')
        rival_notices = request(rival, 'notifications.php')
        assert 'HTTP buy-now listing sold for £40.00 with Buy now.' in rival_notices and 'You bought it!' not in rival_notices
        finished_row = row(request(guest, 'browse.php?show=finished&keyword=buy-now'), 'HTTP buy-now listing')
        assert 'Sold for £40.00.' in finished_row and 'This auction has ended' in finished_row and 'Buy now £' not in finished_row
        assert 'HTTP buy-now listing' not in request(guest, 'browse.php?keyword=buy-now')
        assert 'To PixelFox B for £40.00. Payment awaited.' in row(request(seller, 'mylistings.php'), 'HTTP buy-now listing')
        done('buy now sells the item at once to one buyer; a later buyer and a later bid are refused, and everyone involved is notified')

        # Browse, My Watchlist and Recommended each close an auction that is past its end time.
        def end_now(title):
            auction_id = scalar('SELECT auctionID FROM Auction WHERE title=?', (title,))
            assert scalar('SELECT status FROM Auction WHERE auctionID=?', (auction_id,)) == 'open'
            db.execute("UPDATE Auction SET endsAt=datetime('now', '-1 minute') WHERE auctionID=?", (auction_id,))
            db.commit()
            return auction_id
        # The buyer watches two of them first, to read the outcome from My Watchlist afterwards.
        for title in ('Database book collection', 'Oak desk lamp'):
            watched_id = scalar('SELECT auctionID FROM Auction WHERE title=?', (title,))
            watched_token = csrf_token(request(buyer, f'listing.php?item_id={watched_id}'), 'watchlist_action.php')
            request(buyer, 'watchlist_action.php', {'auction_id': watched_id, 'action': 'watch', 'csrf_token': watched_token})
        books_id = end_now('Database book collection')
        assert 'Database book collection' not in request(guest, 'browse.php')
        assert scalar('SELECT status FROM Auction WHERE auctionID=?', (books_id,)) == 'unsold'
        assert 'Your auction Database book collection ended without a qualifying winning bid.' in request(seller, 'notifications.php')
        lamp_id = end_now('Oak desk lamp')
        # The page load that closes the lamp auction already shows its outcome.
        closed_page = request(buyer, 'mywatchlist.php')
        assert '<span class="badge badge-success">Won</span> You won it for £15.00.' in row(closed_page, 'Oak desk lamp')
        assert '<span class="badge badge-secondary">Not sold</span> No bids.' in row(closed_page, 'Database book collection')
        assert scalar('SELECT status FROM Auction WHERE auctionID=?', (lamp_id,)) == 'sold'
        assert scalar('SELECT COUNT(*) FROM SaleOrder WHERE auctionID=?', (lamp_id,)) == 1
        racket_id = end_now('Tennis racket')
        request(rival, 'recommendations.php')
        assert scalar('SELECT status FROM Auction WHERE auctionID=?', (racket_id,)) == 'unsold'
        assert scalar('SELECT COUNT(*) FROM SaleOrder WHERE auctionID=?', (racket_id,)) == 0
        done('browse, watchlist and recommendations close auctions that are past their end time')

        request(buyer, 'logout.php', expected=405)
        request(buyer, 'logout.php', {'csrf_token': ''}, expected=403)
        logout_token = csrf_token(request(buyer, 'myorders.php'), 'logout.php')
        request(buyer, 'logout.php', {'csrf_token': logout_token})
        request(buyer, 'myorders.php', expected=403)
        request(buyer, 'place_bid.php', bid, expected=403)
        assert not db.execute('PRAGMA foreign_key_check').fetchall()
        done('logout token/method, session removal and final foreign-key integrity')
    print(f'HTTP: {passed} scenario groups passed; no external email sent.')


def main():
    with tempfile.TemporaryDirectory(prefix='stage2-auction-test-') as temporary:
        database = Path(temporary) / 'demo.sqlite'
        env = dict(os.environ, DB_DSN=f'sqlite:{database}', MAIL_TRANSPORT='log')
        subprocess.run([PHP, 'bin/setup.php', '--demo'], cwd=ROOT, env=env, check=True)
        with socket.socket() as probe:
            probe.bind(('127.0.0.1', 0))
            port = probe.getsockname()[1]
        address = f'127.0.0.1:{port}'
        with (Path(temporary) / 'server.log').open('w+') as log:
            server = subprocess.Popen(
                [PHP, '-d', 'display_errors=0', '-d', 'log_errors=1', '-S', address, '-t', 'stage2'],
                cwd=ROOT, env=env, stdout=log, stderr=log,
            )
            try:
                for _ in range(50):
                    if server.poll() is not None:
                        log.seek(0)
                        raise RuntimeError(log.read())
                    try:
                        with socket.create_connection(('127.0.0.1', port), timeout=0.1):
                            break
                    except OSError:
                        time.sleep(0.1)
                else:
                    raise RuntimeError("PHP didn't start.")
                run(f'http://{address}', database)
                log.flush()
                log.seek(0)
                output = log.read()
                assert not re.search(r'(?:PHP )?(?:Warning|Fatal error|Parse error|Deprecated):', output), output
                print('PASS PHP server log has no warnings, deprecations or fatal errors')
            except Exception:
                log.seek(0)
                print(log.read())
                raise
            finally:
                server.terminate()
                server.wait(timeout=5)


if __name__ == '__main__':
    main()
