# COMP0178-08 auction site (Stage 3)

This folder holds the complete auction website. It builds on the group's Stage 2 PHP pages in `stage2/` and adds `src/AuctionService.php`, which carries the bidding, settlement, watchlist, notification and recommendation logic.

- Money and auction-state checks are done by the PHP service, using whole pence.
- Closing an auction writes the new status, the order and the notifications in one transaction.
- The listing page refreshes the bid details every five seconds and keeps any amount the user is typing.

## Folder layout

| Path | Contents |
|---|---|
| `stage2/` | The website pages. Serve only this folder. |
| `src/` | `AuctionService.php` (database logic), `PhotoStore.php` (item photos) and `Mailer.php` (email queue and SMTP). |
| `sql/` | Matching MySQL and SQLite schemas. |
| `bin/` | `setup.php`, `close-auctions.php`, `send-emails.php`. |
| `tests/` | Integration, email-queue and website tests. |
| `demo-photos/` | The pictures of the demo items. Setup stores a copy of each one. |
| `storage/` | The local SQLite database file and, in `storage/photos/`, the item photos. Git ignores both. |

## Run the demo locally

Requirements: PHP 8.x with PDO, the driver for the chosen database (`pdo_sqlite` or `pdo_mysql`) and `mbstring`. The `gd` and `exif` extensions are optional; see "Item photos" below.

Run these from this folder:

```sh
php bin/setup.php --demo
php -S 127.0.0.1:8080 -t stage2
```

Then open `http://127.0.0.1:8080`.

With no `.env` file the site uses SQLite and creates `storage/auction.sqlite`. That file is not in the repository, so everyone runs the setup command once after cloning. Setup only works on an empty database: it refuses to run if the tables already exist. To start again, delete `storage/auction.sqlite` and the `storage/photos` folder, and run it again.

### Using MySQL or MariaDB

1. Create a separate, empty database for the demo.
2. Copy `.env.example` in this folder to `.env`, and set `DB_DSN`, `DB_USER` and `DB_PASSWORD`.
3. Run the same two commands as above.

If the group already has a database, compare it with `sql/schema.mysql.sql` first, especially `Bid`, `SaleOrder`, `Rating`, `notifications` and `email_outbox`. Do not submit the local `.env` file.

### Item photos

A seller can add one photo to an auction, on the create form or later on the edit page.

- **Where they are kept:** the files go into `storage/photos/`, outside the web folder, and `stage2/photo.php` sends them to the browser. The database stores only the file name, in `Auction.photoFile`. To keep them somewhere else, set `PHOTO_DIR` in `.env` to a full folder path.
- **Write access:** the web server must be able to create `storage/photos/` and write to it. The built-in PHP server runs as you, so it needs nothing. If an upload under Apache fails with "The photo could not be stored", give the web server's user write access to `storage/`.
- **What is accepted:** one JPEG, PNG or WebP picture of at most 5 MB and 20 megapixels. PHP's own `upload_max_filesize` applies too and is 2 MB by default; the create form shows the limit in force. The file is checked by reading it, not by its name, and it is stored under a new random name.
- **With `gd` and `exif`:** the picture is turned upright, fitted inside 1200 × 1200 pixels and saved again as a JPEG, which removes its metadata (camera, date and location).
- **Without them:** the picture is stored as it arrived. Everything else works the same. To switch `gd` on, remove the semicolon in front of `extension=gd` in `php.ini` and restart the web server.
- **Demo photos:** `php bin/setup.php --demo` stores a copy of each picture in `demo-photos/` for its demo auction. A picture that is missing or cannot be stored is left out, and setup carries on.

### Updating a database made before 5 December 2026

Four things were added to the schema on 4 and 5 December 2026, and the date columns changed type. A database created by an earlier version of `bin/setup.php` lacks the four additions, and the listing pages, Browse and My Orders will not load until it has them.

For the SQLite demo, delete `storage/auction.sqlite` and run `php bin/setup.php --demo` again. For MySQL or MariaDB, the statements below add what is missing and keep the data.

1. `SaleOrder` gained a `completedAt` column, the time the seller confirmed payment. The second statement gives orders that were already completed their sale time as the payment time, because the real time was never stored.

```sql
ALTER TABLE SaleOrder ADD COLUMN completedAt DATETIME NULL DEFAULT NULL;
UPDATE SaleOrder SET completedAt = createdAt WHERE status = 'completed';
ALTER TABLE SaleOrder ADD CHECK ((status = 'awaiting_payment' AND completedAt IS NULL) OR (status = 'completed' AND completedAt IS NOT NULL));
```

2. A new `Rating` table holds the buyer's rating of the seller, at most one per order.

```sql
CREATE TABLE Rating (
 orderID INTEGER PRIMARY KEY,
 stars TINYINT NOT NULL CHECK (stars BETWEEN 1 AND 5),
 comment VARCHAR(500),
 createdAt DATETIME NOT NULL,
 FOREIGN KEY (orderID) REFERENCES SaleOrder(orderID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

3. `Auction` gained an optional `buyNowPrice` column, the price at which a buyer can buy the item at once.

```sql
ALTER TABLE Auction ADD COLUMN buyNowPrice DECIMAL(10,2) NULL AFTER reservePrice;
ALTER TABLE Auction ADD CHECK (buyNowPrice IS NULL OR (buyNowPrice > startingPrice AND (reservePrice IS NULL OR buyNowPrice >= reservePrice)));
```

4. `Auction` gained an optional `photoFile` column, the file name of the item's photo. No two auctions may share a file. The auctions already in the database keep working without a photo.

```sql
ALTER TABLE Auction ADD COLUMN photoFile VARCHAR(100) NULL UNIQUE AFTER buyNowPrice;
```

5. The date columns are now `DATETIME` instead of `TIMESTAMP`. MariaDB before 10.10 (the version in XAMPP) and MySQL 5.7 give a `TIMESTAMP` column a default and an `ON UPDATE CURRENT_TIMESTAMP` of their own, so an auction's start time changed whenever the auction was updated, and closing an auction failed. On MySQL 8 and later the old columns behave correctly, and this step only makes the database match the current schema. Run the first line with the others: it keeps the stored times in UTC.

```sql
SET time_zone = '+00:00';
ALTER TABLE `User` MODIFY createdAt DATETIME NOT NULL;
ALTER TABLE Auction MODIFY startsAt DATETIME NOT NULL, MODIFY endsAt DATETIME NOT NULL;
ALTER TABLE Bid MODIFY placedAt DATETIME NOT NULL;
ALTER TABLE WatchlistEntry MODIFY watchedAt DATETIME NOT NULL;
ALTER TABLE SaleOrder MODIFY createdAt DATETIME NOT NULL, MODIFY completedAt DATETIME NULL DEFAULT NULL;
ALTER TABLE Rating MODIFY createdAt DATETIME NOT NULL;
```

### Running under XAMPP or MAMP

1. Copy this whole `stage3-auction` folder into the server's `htdocs` folder.
2. Set up MySQL or MariaDB as above, then run `php bin/setup.php --demo` from the copied folder. If `php` is not on the command path, use the `php` that comes with XAMPP or MAMP.
3. Open `http://localhost/stage3-auction/stage2/`. MAMP's default address is `http://localhost:8888/stage3-auction/stage2/`.

Two `.htaccess` files keep the rest of the folder private. The one in this folder blocks browser access to everything, and `stage2/.htaccess` allows it again for the website pages. Without them a browser could download `.env` and run the scripts in `bin/` and `tests/`. They need Apache 2.4 with `AllowOverride All`, the usual XAMPP and MAMP setting. To check they are working, open `http://localhost/stage3-auction/.env`: it must show "Forbidden". The built-in PHP server ignores these files.

## Demo accounts and data

The four demo accounts share the password `DemoPass!2026`.

| Email | Role |
|---|---|
| `zimu@example.test` | Seller |
| `leah@example.test` | Buyer |
| `taylor@example.test` | Buyer |
| `both@example.test` | Buyer and seller |

The demo creates 17 auctions across the five categories: 13 running, 2 sold and 2 not sold, with 14 bids, 8 watchlist entries, 2 orders and 1 seller rating. Every one of them has a photo.

What the demo data shows:

- **Browse:** the 13 running auctions fill two pages (ten per page), and every category has at least two of them, so search, the category filter, sorting and the page links all have something to show. Each row names its category. Choosing **Finished auctions** in the search bar lists the four ended auctions instead, each with a badge and a note saying how it ended: Sold (with the price) or Not sold. An auction that its seller cancelled is listed there too, with a Cancelled badge.
- **Item photos:** Browse, My Listings, My Watchlist and Recommended show a small photo at the start of each row, and the listing page shows the whole photo above the details. Every demo auction has a photo. A listing created without one shows a grey "No photo" box in its row, and its page says the seller has not added a photo. To try an upload: `zimu@example.test` clicks **Create auction**, fills in the form and chooses a picture. To replace or remove a photo: the seller opens **Laptop in original box**, clicks **Edit listing**, and either chooses a new file or ticks **Remove the current photo**. Like the rest of the listing, the photo can be changed until the first bid.
- **Item details:** each listing page shows the category, the seller's name with the average of their ratings, and the condition the seller entered, above the description. The category is a link to **Browse** filtered to that category. A seller looking at their own listing sees "(you)" after their name. The demo uses the conditions New, Used — like new, Used — good and Used — fair. A listing created without a condition shows no condition line.
- **Bidding:** `leah@example.test` and `taylor@example.test` can view **City bicycle** in two separate sessions. The highest bid starts at £51 and the lowest next bid is £52. **Mechanical keyboard** has a longer bid history: four bids alternating between the two buyers.
- **Buy now:** a seller can give an auction an optional buy-now price on the create form. It must be higher than the starting price and at least the reserve price. While the auction runs, its listing page shows a **Buy now for £…** button to buyers, and Browse, My Watchlist, Recommended and My Listings show the price on the row. Clicking the button ends the auction at once: the purchase is stored as the winning bid, the auction is marked sold, the order appears under **My Orders**, and the buyer, the seller, the other bidders and the watchers are notified. Ordinary bids must stay below the buy-now price; when the next bid would reach it, the bid form goes away and only Buy now is left. In the demo, **Tennis racket** (£30.00, with one bid of £18.00), **Running trainers, size 9** (£38.00) and **Garden tool set** (£45.00) have a buy-now price. To try it: `leah@example.test` opens **Garden tool set** and clicks **Buy now for £45.00**.
- **Seller view:** `zimu@example.test` sees the highest bid and bid count under **My Listings**, and one outcome line per auction: Running (with whether the reserve is met), Sold (the buyer, the price and whether it is paid), Not sold (no bids, or the highest bid was below the reserve) or Cancelled.
- **Editing a listing:** until a listing receives its first bid, its seller can open it and click **Edit listing** to correct the title, details, condition, category or photo. The prices and the end time cannot be changed, and buyers watching the listing get a notification. **Laptop in original box** and **Garden tool set** have no bids, so `zimu@example.test` can try it on them.
- **Buyer view:** **My Bids** has one row per auction the buyer has bid on, with their highest bid, the current highest bid and a status: Winning, Outbid, Won, Lost or Not sold. `leah@example.test` starts with **Brass table lamp** Winning, **City bicycle** and **Mechanical keyboard** Outbid (each with the lowest bid that would take the lead), **Chaise longue** Won and **Wireless speaker** Not sold. `both@example.test` has the Lost example, **Silver ring**.
- **Outcomes:** **Chaise longue** shows a sale and its order. **Silver ring** shows a sale with two bidders that has been paid. **Wristwatch** ended with no bids, and **Wireless speaker** ended with a bid below its reserve. The demo has no cancelled auction. To make one: `both@example.test` opens **Ukulele with padded bag**, which has no bids, and clicks **Cancel auction**. It moves to **Finished auctions** with a Cancelled badge, and `taylor@example.test`, who watches it, gets a notification and sees it as Cancelled on **My Watchlist**.
- **Orders:** **My Orders** lists what an account bought and what it sold, with the other person's name and email, the price and the status. Only the buyer and the seller of a sale see each other's email. The chaise longue order starts as Awaiting payment. `zimu@example.test` clicks **Mark as paid** when the money has arrived: the order becomes Completed, both sides see the time it was paid, and `leah@example.test` gets a notification. The silver ring order, between `zimu@example.test` and `taylor@example.test`, is already Completed and shows its payment time.
- **Seller ratings:** once an order is Completed, its buyer can rate the seller from 1 to 5 stars on **My Orders**, once, with an optional comment. Both people in the sale see the rating on the order, and the seller gets a notification. Every listing page shows the seller's average and the number of ratings next to their name. `taylor@example.test` has given `zimu@example.test` 4 stars for the silver ring, so the seller's listings start at "★ 4.0 out of 5 (1 rating)"; `both@example.test` has no ratings yet. To see the average change: `zimu@example.test` marks the chaise longue as paid, then `leah@example.test` rates it.
- **Watchlist:** `leah@example.test` watches **City bicycle** and **Compact zoom camera**, `taylor@example.test` watches **Mechanical keyboard** and **Ukulele with padded bag**, and `both@example.test` watches **Compact zoom camera**. The listing page has an add/remove watchlist button. **My Watchlist** lists running auctions first, the soonest to end at the top, the same order as My Bids.
- **Watchlist outcomes:** `leah@example.test` also watches three finished auctions, and **My Watchlist** shows what happened to each: **Chaise longue** Won, **Silver ring** Sold (to another buyer, with the price) and **Wireless speaker** Not sold (the reserve price was not met). A watched auction that is cancelled shows as Cancelled. The reserve amount is not shown to buyers. The buyer's **Notifications** page has the matching message for the silver ring, because watchers are told when a watched auction sells or is cancelled.
- **Recommendations:** each buyer's **Recommended** page lists auctions that similar buyers are bidding on. A buyer is similar if they bid in the same category (1 point per shared category) or on the same auction (2 more points). `leah@example.test` is recommended **Wireless earbuds** and **Compact zoom camera** first, because the rival bid on them and shares two auctions with the buyer. **Tennis racket** comes last: it is in the demo to show a category-only match.
- **Notifications:** each account sees only its own notifications. The navigation bar shows the number of unread ones next to **Notifications** on every page, and the number goes away when the user clicks **Mark all as read**. `leah@example.test` starts with 7 unread.

## Closing auctions and sending email

- Due auctions are settled when someone opens any page that shows auctions: Browse, a listing, My Bids, My Watchlist, Recommended, My Listings, My Orders or Notifications. Settling creates the order and the notifications, so a winner hears about it as soon as anyone visits the site. A buy-now purchase does not wait for this: it closes its auction in the same request.
- To settle auctions when nobody is visiting, run `php bin/close-auctions.php` on a schedule.
- Emails are queued in the `email_outbox` table. Nothing is sent unless `MAIL_TRANSPORT=smtp` and the SMTP settings are in `.env`, and you run `php bin/send-emails.php --send`.

## Libraries used

The PHP code uses no packages (no Composer, no npm), and the Python test uses only the standard library. The pages use four front-end libraries, all taken from the coursework starter code.

| Library | Version | How the pages load it |
|---|---|---|
| Bootstrap (CSS and JS bundle) | 4.5.1 | Local files `stage2/css/bootstrap.min.css` and `stage2/js/bootstrap.bundle.min.js` |
| jQuery | 3.5.1 | CDN link in `stage2/footer.php` |
| Popper | 1.16.0 | CDN link in `stage2/footer.php` |
| Font Awesome | 4.7.0 | CDN link in `stage2/header.php` |

jQuery, Popper and Font Awesome need no installation, only an internet connection when a page loads. `stage2/css/custom.css` is the site's own stylesheet, not a library, and `stage2/img/logo.svg` is the site's own logo, drawn for this project.

### Installing Bootstrap

The coursework rules say library files must not be submitted, so the submission zip leaves out these four files:

- `stage2/css/bootstrap.min.css` and `stage2/css/bootstrap.min.css.map`
- `stage2/js/bootstrap.bundle.min.js` and `stage2/js/bootstrap.bundle.min.js.map`

Without them the pages load without styling. Only the two `.min` files are needed; the `.map` files are for browser debugging. Put them back from either source:

1. The coursework starter code (`auction.zip` on Moodle): copy `css/bootstrap.min.css` into `stage2/css/` and `js/bootstrap.bundle.min.js` into `stage2/js/`.
2. The published Bootstrap 4.5.1 release. Run from this folder:

```sh
mkdir -p stage2/js
curl -L -o stage2/css/bootstrap.min.css https://cdn.jsdelivr.net/npm/bootstrap@4.5.1/dist/css/bootstrap.min.css
curl -L -o stage2/js/bootstrap.bundle.min.js https://cdn.jsdelivr.net/npm/bootstrap@4.5.1/dist/js/bootstrap.bundle.min.js
```

### Making the submission zip

Run this from the repository root, after committing. It packs this folder as it is in the last commit, without the four Bootstrap files, into `output/`, a folder that Git ignores. The local `.env` file, the database file and the uploaded photos are not in Git, so they are left out as well.

```sh
mkdir -p output
git archive --format=zip --output=output/COMP0178-Group08-source.zip HEAD stage3-auction ':(exclude)stage3-auction/stage2/css/bootstrap.min.css*' ':(exclude)stage3-auction/stage2/js/bootstrap.bundle.min.js*'
```

## How the code relates to the lectures

| Lecture material | Where it is used |
|---|---|
| 1b SQL, pp. 40–46 and 58–60 | Browse and the seller list use `LEFT JOIN` with `GROUP BY`, `MAX` and `COUNT` to get each auction's current price and bid count, including auctions with no bids. My Bids groups one buyer's bids by auction with `GROUP BY` and `COUNT`, then uses `LEFT JOIN` to the order to find the winner of a sold auction. The seller list uses the same `LEFT JOIN` to the order and its winning bid; those columns are `NULL` for an auction that has not sold. A seller's rating is `COUNT` and `AVG` over the ratings joined to their orders and auctions. |
| 1b SQL, p. 73, and the InnoDB section of Lab 3 | On MySQL, bidding, buy-now purchases and settlement use transactions and row locks, so reading the highest bid and writing a new one happen one at a time per auction. Two buyers who click Buy now at the same moment are handled one after the other: the first gets the item and the second is told the auction has ended. |
| 2 Database Design | Buyers and auctions are linked through `Bid`. An order points to the winning bid; foreign keys and unique constraints ensure the winning bid belongs to that auction and each auction has at most one order. My Orders finds the buyer through the winning bid and the seller through the auction, so the order stores neither of them a second time. An order also stores the time it was paid, and a `CHECK` constraint keeps that time empty until the order is completed and filled in afterwards. A rating uses its order's ID as its own primary key, so an order has at most one rating, and it stores neither the buyer nor the seller because the order already leads to both. A buy-now purchase is stored as a bid at the buy-now price, so its order points to a winning bid like every other order and needs no columns of its own. An auction stores only the file name of its photo, and a unique constraint keeps two auctions from pointing at the same file. |
| Lab 4, pp. 13–15 | All pages use the shared `db.php` connection and handle forms in PHP. Every query uses PDO bound parameters. |

## Tests

```sh
php tests/integration.php
php tests/mail_worker.php
python3 tests/http_stage2.py
```

Verified with PHP 8.5.11 on 5 December 2026. The rows marked "7 December" were run again on 7 December 2026, on a copy unpacked from the submission zip:

| Suite | Result |
|---|---|
| Integration, SQLite | 41 of 41 pass (also 7 December) |
| Integration, MySQL 26.7.0 | 46 of 46 pass (adds five tests for simultaneous bids, buy-now purchases and settlement) (also 7 December) |
| The same MySQL started with `explicit_defaults_for_timestamp=OFF`, the default of MariaDB before 10.10 and MySQL 5.7, in strict and non-strict SQL modes | Setup completes and 46 of 46 pass |
| Integration, MariaDB 10.6.28, in its default strict SQL mode and in non-strict mode (7 December). Like MariaDB 10.4 in XAMPP, it has `explicit_defaults_for_timestamp=OFF` | Setup completes and 46 of 46 pass in both modes |
| Email queue (`mail_worker.php`) | 9 of 9 pass, using a simulated sender (also 7 December) |
| `bin/send-emails.php --send` against a local test SMTP server | The 21 queued emails of a demo run arrive, over STARTTLS and over implicit TLS; a wrong password and an untrusted certificate are refused and the email stays queued |
| Website (`http_stage2.py`) | 43 of 43 scenario groups pass, also with `gd` or `exif` switched off (also 7 December) |
| Website on MySQL 26.7.0 and on MariaDB 10.6.28 in strict and non-strict mode, through PHP's built-in server (7 December). This was a separate scripted check over HTTP, because `http_stage2.py` uses SQLite | After `php bin/setup.php --demo`, every page loads without a PHP warning for a guest and the four demo accounts, including all 17 listing pages and the demo photos. Registering signs the new user in; a bid appears for the other buyer; Buy now creates an order for both sides; Mark as paid and a rating change the seller's average; an auction that reaches its end time is won by the highest bidder, and both sides get a notification and an order |
| Apache 2.4.67 (PHP through PHP-FPM) with MySQL, folder placed under the web root | Every page loads for a guest and the four demo accounts; everything outside `stage2/` returns 403 |
| Real browser | The login pop-up opens, a bid placed in a second session appears on the listing page without a reload, a new bid changes the My Bids status from Outbid to Winning, the seller's Mark as paid button changes an order to Completed and shows the payment time, a buyer's rating of that order appears for both sides and changes the seller's average on the listing page, a click on Buy now sells the item at once and puts the order under My Orders, My Listings shows an outcome line for every auction, My Watchlist shows one for every finished auction, the navigation bar shows the unread notification count, a seller's edit of an unbid listing is saved, Browse lists finished auctions with their outcome, and the demo photos show in the lists and on the listing pages, where a seller's uploaded photo appears and can be replaced or removed |

Also checked: the HTML of every page, for a guest and the four demo accounts (170 pages), is well formed: tags are balanced, ids are unique and every label points at its field. The code uses no function or syntax newer than PHP 8.2, the version in XAMPP; this was checked by reading the code, not by running it on 8.2.

Not verified: MariaDB 10.4 itself (the version in XAMPP; 10.6 was tested instead), XAMPP's and MAMP's own Apache and PHP builds, and delivery through a real email provider.

The website test starts its own PHP server on a local port with a temporary SQLite file. It expects the two Bootstrap files to be in place (see "Installing Bootstrap"). It covers valid bids, rejected amounts and invalid input, guests, missing form tokens, late bids, live updates read from a second session, the My Bids status before and after an auction closes, the outcome notifications for buyer and seller, the unread notification count in the navigation bar, editing a listing before its first bid, the category on Browse rows and the Browse list of finished auctions, the seller marking an order as paid and the payment time shown to both sides, the buyer rating the seller of a paid order (once, and not before payment) and the average on the listing page, the buy-now price on the create form and the lists, item photos (shown in the lists and on listing pages, uploaded with a new auction, replaced and removed on the edit page, and refused when the file is not a picture or is too large), a buy-now purchase that sells the item at once and refuses a later buyer or bid, the outcome shown on the seller list (including an auction that ends below its reserve), the outcome shown on My Watchlist for won, sold, unsold and cancelled auctions, and Browse, My Watchlist and Recommended closing an auction that is past its end time. If `php` is not on the command path, set `PHP_BIN` to the PHP binary (for example MAMP's) before running it.

The MySQL integration run empties every table in its database, so it refuses any database name other than `auction_eight_test`:

```sh
TEST_DSN='mysql:host=127.0.0.1;port=3306;dbname=auction_eight_test;charset=utf8mb4' \
TEST_DB_USER='your_test_user' TEST_DB_PASS='your_test_password' php tests/integration.php
```
