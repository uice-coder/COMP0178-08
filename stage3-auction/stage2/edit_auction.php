<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/utilities.php';
require_once __DIR__ . '/../src/AuctionService.php';
require_once __DIR__ . '/../src/PhotoStore.php';
session_start();

if (empty($_SESSION['userID']) || empty($_SESSION['is_seller'])) {
    http_response_code(403);
    exit('Sign in as a seller to edit a listing.');
}
$userId = (int) $_SESSION['userID'];
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';

// When the photo makes the request larger than the server accepts, PHP drops every form field.
if ($isPost && empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    http_response_code(413);
    exit('The upload is too large. Go back and choose a smaller photo.');
}

// The form is opened with ?item_id=..., and posts the same ID back as auction_id.
$auctionId = $isPost
    ? filter_input(INPUT_POST, 'auction_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : filter_input(INPUT_GET, 'item_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$auctionId) {
    http_response_code(400);
    exit('Invalid auction ID.');
}

try {
    $service = new AuctionService(connect_db());

    if ($isPost) {
        $submitted_token = $_POST['csrf_token'] ?? null;
        $session_token = $_SESSION['csrf_token'] ?? null;

        if (
            !is_string($submitted_token) ||
            !is_string($session_token) ||
            strlen($submitted_token) !== 64 ||
            !hash_equals($session_token, $submitted_token)
        ) {
            http_response_code(403);
            exit('Your form expired. Please go back and try again.');
        }

        // Each field must be plain text; an array in its place is rejected.
        $fields = [];
        foreach (['auctionTitle', 'auctionDetails', 'auctionCondition', 'auctionCategory'] as $name) {
            $value = $_POST[$name] ?? '';
            if (!is_string($value)) {
                http_response_code(400);
                exit('Invalid form data.');
            }
            $fields[$name] = $value;
        }

        $changes = [
            'title' => $fields['auctionTitle'],
            'description' => $fields['auctionDetails'],
            'item_condition' => $fields['auctionCondition'],
            'category_id' => $fields['auctionCategory'],
        ];
        $photos = new PhotoStore(photo_dir());
        $newPhoto = null;
        try {
            // A new photo replaces the current one; ticking "Remove" without a new photo leaves the listing with none.
            $newPhoto = $photos->saveUpload($_FILES['auctionPhoto'] ?? null);
            if ($newPhoto !== null) {
                $changes['photo_file'] = $newPhoto;
            } elseif (($_POST['removePhoto'] ?? '') === '1') {
                $changes['photo_file'] = null;
            }
            // The service checks the owner, that there are no bids yet, and each value.
            $unusedPhoto = $service->updateAuction($userId, $auctionId, $changes);
        } catch (DomainException $exception) {
            // Nothing was saved, so a photo stored a moment ago is not kept.
            $photos->delete($newPhoto);
            http_response_code(422);
            exit(htmlspecialchars($exception->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        } catch (Throwable $exception) {
            $photos->delete($newPhoto);
            throw $exception;
        }
        // The file of a replaced or removed photo is deleted once the change is saved.
        $photos->delete($unusedPhoto);

        header('Location: listing.php?item_id=' . $auctionId, true, 303);
        exit;
    }

    $service->settleDue();
    try {
        $auction = $service->auction($auctionId);
    } catch (DomainException $exception) {
        http_response_code(404);
        exit('Auction not found.');
    }
    $categories = $service->categories();
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    http_response_code(500);
    exit('The listing could not be loaded or saved. Please try again.');
}

// The same rule as the service: only the seller, and only before the first bid.
if ($auction['seller_id'] !== $userId) {
    http_response_code(403);
    exit('Only the seller can edit this auction.');
}
if ($auction['status'] !== 'open' || $auction['ends_at'] <= gmdate('Y-m-d H:i:s') || $auction['bid_count'] > 0) {
    http_response_code(422);
    exit('Only an unbid, unexpired open auction can be edited.');
}

$escape = fn(?string $text): string => htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

header('Cache-Control: no-store');
require __DIR__ . '/header.php';
?>
<div class="container">
<div style="max-width: 800px; margin: 10px auto">
  <h2 class="my-3">Edit listing</h2>
  <div class="card">
    <div class="card-body">
      <!-- A form that sends a file must use multipart/form-data. -->
      <form method="post" action="edit_auction.php" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="auction_id" value="<?= $auctionId ?>">
        <div class="form-group row">
          <label for="auctionTitle" class="col-sm-2 col-form-label text-right">Title of auction</label>
          <div class="col-sm-10">
            <input type="text" class="form-control" id="auctionTitle" name="auctionTitle" minlength="3" maxlength="200" value="<?= $escape($auction['title']) ?>" required>
          </div>
        </div>
        <div class="form-group row">
          <label for="auctionDetails" class="col-sm-2 col-form-label text-right">Details</label>
          <div class="col-sm-10">
            <textarea class="form-control" id="auctionDetails" name="auctionDetails" rows="4" minlength="10" required><?= $escape($auction['description']) ?></textarea>
          </div>
        </div>
        <div class="form-group row">
          <label for="auctionCondition" class="col-sm-2 col-form-label text-right">Item condition</label>
          <div class="col-sm-10">
            <input type="text" class="form-control" id="auctionCondition" name="auctionCondition" maxlength="100" value="<?= $escape($auction['item_condition']) ?>">
          </div>
        </div>
        <div class="form-group row">
          <label for="auctionCategory" class="col-sm-2 col-form-label text-right">Category</label>
          <div class="col-sm-10">
            <select class="form-control" id="auctionCategory" name="auctionCategory" required>
              <?php foreach ($categories as $category): ?>
                <option value="<?= (int) $category['id'] ?>"<?= (int) $category['id'] === $auction['category_id'] ? ' selected' : '' ?>><?= $escape($category['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="form-group row">
          <label for="auctionPhoto" class="col-sm-2 col-form-label text-right">Photo</label>
          <div class="col-sm-10">
            <?php if ($auction['photo_file'] !== null): ?>
              <img class="photo-preview d-block mb-2" src="<?= $escape(photo_url($auction['photo_file'])) ?>" alt="Current photo of <?= $escape($auction['title']) ?>">
            <?php else: ?>
              <p class="form-control-plaintext text-muted">This listing has no photo yet.</p>
            <?php endif; ?>
            <input type="file" class="form-control-file" id="auctionPhoto" name="auctionPhoto" accept="image/jpeg,image/png,image/webp" aria-describedby="photoHelp">
            <small id="photoHelp" class="form-text text-muted">
              Optional. <?= $auction['photo_file'] !== null ? 'Choose a file to replace the current photo.' : 'Choose a file to add a photo.' ?>
              JPEG, PNG or WebP, up to <?= PhotoStore::maxUploadText() ?>.
            </small>
            <?php if ($auction['photo_file'] !== null): ?>
              <div class="form-check mt-2">
                <input type="checkbox" class="form-check-input" id="removePhoto" name="removePhoto" value="1">
                <label class="form-check-label" for="removePhoto">Remove the current photo</label>
              </div>
            <?php endif; ?>
          </div>
        </div>
        <p class="text-muted">The prices and the end time cannot be changed. This listing can be edited until it receives its first bid.</p>
        <button type="submit" class="btn btn-primary">Save changes</button>
        <a class="btn btn-outline-secondary" href="listing.php?item_id=<?= $auctionId ?>">Back to listing</a>
      </form>
    </div>
  </div>
</div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
