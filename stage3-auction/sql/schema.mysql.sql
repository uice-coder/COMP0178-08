-- COMP0178-08 final ER model, implemented directly. Money is GBP DECIMAL(10,2); dates UTC.
-- Select an EMPTY database. This script never drops existing application data.
-- Dates are DATETIME, not TIMESTAMP: MariaDB before 10.10 and MySQL 5.7 give a TIMESTAMP column a default and an
-- "ON UPDATE CURRENT_TIMESTAMP" of their own, which would change startsAt whenever an auction is updated.
CREATE TABLE `User` (
 userID INTEGER AUTO_INCREMENT PRIMARY KEY,
 email VARCHAR(255) NOT NULL UNIQUE,
 firstName VARCHAR(100) NOT NULL,
 lastName VARCHAR(100) NOT NULL,
 passwordHash VARCHAR(255) NOT NULL,
 createdAt DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE Buyer (
 userID INTEGER PRIMARY KEY,
 FOREIGN KEY (userID) REFERENCES `User`(userID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE Seller (
 userID INTEGER PRIMARY KEY,
 FOREIGN KEY (userID) REFERENCES `User`(userID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE Category (
 categoryID INTEGER AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(100) NOT NULL UNIQUE,
 description TEXT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE Auction (
 auctionID INTEGER AUTO_INCREMENT PRIMARY KEY,
 sellerID INTEGER NOT NULL,
 categoryID INTEGER NOT NULL,
 title VARCHAR(200) NOT NULL,
 description TEXT NOT NULL,
 itemCondition VARCHAR(100),
 startingPrice DECIMAL(10,2) NOT NULL CHECK (startingPrice > 0),
 reservePrice DECIMAL(10,2),
 buyNowPrice DECIMAL(10,2),
 -- Added after the ER model: the file name of the item's photo. The file itself is kept in storage/photos.
 photoFile VARCHAR(100) UNIQUE,
 bidIncrement DECIMAL(10,2) NOT NULL CHECK (bidIncrement > 0),
 startsAt DATETIME NOT NULL,
 endsAt DATETIME NOT NULL,
 status VARCHAR(30) NOT NULL DEFAULT 'open' CHECK (status IN ('open','sold','unsold','cancelled')),
 FOREIGN KEY (sellerID) REFERENCES Seller(userID),
 FOREIGN KEY (categoryID) REFERENCES Category(categoryID),
 CHECK (reservePrice IS NULL OR reservePrice >= startingPrice),
 -- Added after the ER model: an optional price at which a buyer can buy the item at once.
 CHECK (buyNowPrice IS NULL OR (buyNowPrice > startingPrice AND (reservePrice IS NULL OR buyNowPrice >= reservePrice))),
 CHECK (endsAt > startsAt),
 INDEX auctions_end (status, endsAt),
 INDEX auctions_category (categoryID, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE Bid (
 bidID INTEGER AUTO_INCREMENT PRIMARY KEY,
 auctionID INTEGER NOT NULL,
 buyerID INTEGER NOT NULL,
 amount DECIMAL(10,2) NOT NULL CHECK (amount > 0),
 placedAt DATETIME NOT NULL,
 FOREIGN KEY (auctionID) REFERENCES Auction(auctionID),
 FOREIGN KEY (buyerID) REFERENCES Buyer(userID),
 UNIQUE KEY bid_identity_auction (auctionID, bidID),
 UNIQUE KEY bid_amount_per_auction (auctionID, amount),
 INDEX bids_buyer (buyerID, auctionID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE WatchlistEntry (
 buyerID INTEGER NOT NULL,
 auctionID INTEGER NOT NULL,
 watchedAt DATETIME NOT NULL,
 PRIMARY KEY (buyerID, auctionID),
 FOREIGN KEY (buyerID) REFERENCES Buyer(userID),
 FOREIGN KEY (auctionID) REFERENCES Auction(auctionID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE SaleOrder (
 orderID INTEGER AUTO_INCREMENT PRIMARY KEY,
 auctionID INTEGER NOT NULL UNIQUE,
 winningBidID INTEGER NOT NULL UNIQUE,
 status VARCHAR(30) NOT NULL DEFAULT 'awaiting_payment' CHECK (status IN ('awaiting_payment','completed')),
 createdAt DATETIME NOT NULL,
 completedAt DATETIME NULL DEFAULT NULL,
 FOREIGN KEY (auctionID) REFERENCES Auction(auctionID),
 FOREIGN KEY (auctionID, winningBidID) REFERENCES Bid(auctionID, bidID),
 CHECK ((status = 'awaiting_payment' AND completedAt IS NULL) OR (status = 'completed' AND completedAt IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Added after the ER model: the buyer's rating of the seller, at most one per order.
-- The order already names both people (buyer through the winning bid, seller through the auction).
CREATE TABLE Rating (
 orderID INTEGER PRIMARY KEY,
 stars TINYINT NOT NULL CHECK (stars BETWEEN 1 AND 5),
 comment VARCHAR(500),
 createdAt DATETIME NOT NULL,
 FOREIGN KEY (orderID) REFERENCES SaleOrder(orderID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Application infrastructure extensions; not additional core ER entities.
CREATE TABLE notifications (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 user_id INTEGER NOT NULL,
 auction_id INTEGER,
 kind VARCHAR(30) NOT NULL,
 message TEXT NOT NULL,
 read_at DATETIME,
 created_at DATETIME NOT NULL,
 FOREIGN KEY (user_id) REFERENCES `User`(userID),
 FOREIGN KEY (auction_id) REFERENCES Auction(auctionID),
 INDEX notifications_user (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE email_outbox (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 notification_id BIGINT UNSIGNED NOT NULL UNIQUE,
 recipient VARCHAR(255) NOT NULL,
 subject VARCHAR(200) NOT NULL,
 body TEXT NOT NULL,
 status VARCHAR(12) NOT NULL DEFAULT 'queued' CHECK (status IN ('queued','sent')),
 attempts INT NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL,
 sent_at DATETIME,
 FOREIGN KEY (notification_id) REFERENCES notifications(id),
 INDEX outbox_status (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
