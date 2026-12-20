<?php
require_once __DIR__ . "/partials/_app.php";
require_once __DIR__ . "/partials/_cool.php";
ww_cool_setup($conn);

$id = (int) ($_GET["id"] ?? $_POST["id"] ?? 0);
$txn = $id > 0 ? db_row($conn,
    "SELECT t.sno, t.title, t.amount, t.type, t.category, t.expense_date, t.expense_time, t.receipt_path, a.name, a.last4
     FROM transactions t LEFT JOIN accounts a ON a.sno = t.account_id
     WHERE t.sno=? AND t.user_id=?", "ii", [$id, $userId]) : null;

if (!$txn) {
    flash_set("error", "Transaction not found.");
    redirect("transactions.php");
}

/** Delete a receipt file, only if it is one of ours under uploads/receipts/. */
function ww_cool_delete_receipt_file(?string $path): void
{
    if (!$path) { return; }
    if (preg_match('#^uploads/receipts/[A-Za-z0-9._-]+$#', $path)) {
        $full = __DIR__ . "/" . $path;
        if (is_file($full)) { @unlink($full); }
    }
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    csrf_check();
    $action = $_POST["action"] ?? "";
    if ($action === "upload") {
        $file = $_FILES["receipt"] ?? null;
        $maxBytes = 5 * 1024 * 1024;
        if (!is_array($file) || ($file["error"] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($file["tmp_name"])) {
            flash_set("error", "Choose a receipt image to upload.");
        } elseif (($file["size"] ?? 0) > $maxBytes) {
            flash_set("error", "Receipt image must be 5 MB or smaller.");
        } else {
            $info = @getimagesize($file["tmp_name"]);
            $types = ["image/jpeg" => "jpg", "image/png" => "png", "image/webp" => "webp"];
            $mime = $info["mime"] ?? "";
            if (!$info || !isset($types[$mime])) {
                flash_set("error", "Only JPG, PNG or WebP images are allowed.");
            } else {
                $dir = __DIR__ . "/uploads/receipts";
                if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
                    flash_set("error", "Could not create the uploads/receipts folder. Check folder permissions.");
                } else {
                    $name = date("Ymd") . "-" . bin2hex(random_bytes(8)) . "." . $types[$mime];
                    if (!move_uploaded_file($file["tmp_name"], $dir . "/" . $name)) {
                        flash_set("error", "Upload failed. Please try again.");
                    } else {
                        ww_cool_delete_receipt_file($txn["receipt_path"] ?? null);
                        db_exec($conn, "UPDATE transactions SET receipt_path=? WHERE sno=? AND user_id=?",
                            "sii", ["uploads/receipts/" . $name, $id, $userId]);
                        flash_set("success", "Receipt saved.");
                    }
                }
            }
        }
    } elseif ($action === "delete") {
        ww_cool_delete_receipt_file($txn["receipt_path"] ?? null);
        db_exec($conn, "UPDATE transactions SET receipt_path=NULL WHERE sno=? AND user_id=?", "ii", [$id, $userId]);
        flash_set("success", "Receipt removed.");
    }
    redirect("receipt.php?id=" . $id);
}

$heading = "Receipt"; $subheading = "Attach a photo of the receipt to this transaction.";
$pageTitle = "Receipt";
include __DIR__ . "/partials/_head.php"; ?>
<body>
<?php include __DIR__ . "/partials/_nav.php"; ?>
<main class="app-main">
  <?php include __DIR__ . "/partials/_topbar.php"; ?>
  <?= ww_cool_css() ?>
  <?= ww_cool_toolbar("") ?>

  <section class="row g-3">
    <div class="col-lg-5"><article class="card-ww">
      <div class="card-head"><h2>Transaction</h2><a class="pill-btn sm" href="transactions.php"><i class="bi bi-chevron-left"></i> Transactions</a></div>
      <p class="mb-1"><span class="tx-title"><span class="tx-avatar"><i class="bi bi-<?= e(category_icon($txn["category"])) ?>"></i></span>
        <strong><?= e($txn["title"]) ?></strong></span></p>
      <div class="stat-value sm <?= $txn["type"] === "income" ? "pos" : "" ?>"><?= $txn["type"] === "income" ? "+" : "-" ?> <?= e(money_plain($txn["amount"])) ?></div>
      <p class="text-secondary mb-0">
        <?= e($txn["category"]) ?> · <?= e(account_label(["name" => $txn["name"] ?? "—", "last4" => $txn["last4"] ?? ""])) ?><br>
        <?= date("d M Y, H:i", strtotime($txn["expense_date"] . " " . $txn["expense_time"])) ?>
      </p>
      <hr>
      <form method="post" enctype="multipart/form-data">
        <?= csrf_field() ?><input type="hidden" name="action" value="upload"><input type="hidden" name="id" value="<?= (int) $txn["sno"] ?>">
        <div class="mb-3"><label class="form-label" for="receipt-file"><?= $txn["receipt_path"] ? "Replace receipt" : "Upload receipt" ?></label>
          <input class="form-control" id="receipt-file" type="file" name="receipt" accept="image/jpeg,image/png,image/webp" required>
          <div class="form-text">JPG, PNG or WebP, up to 5 MB. Stored in uploads/receipts/.</div></div>
        <button class="btn btn-success" style="min-height:46px" type="submit"><i class="bi bi-upload me-1"></i><?= $txn["receipt_path"] ? "Replace" : "Upload" ?> receipt</button>
      </form>
      <?php if ($txn["receipt_path"]): ?>
      <form class="mt-2" method="post" onsubmit="return confirm('Remove this receipt image?');">
        <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $txn["sno"] ?>">
        <button class="btn btn-outline-danger" style="min-height:44px" type="submit"><i class="bi bi-trash me-1"></i>Remove receipt</button>
      </form>
      <?php endif; ?>
    </article></div>

    <div class="col-lg-7"><article class="card-ww ww-cool-fill-card">
      <div class="card-head"><h2>Receipt image</h2></div>
      <?php if ($txn["receipt_path"]): ?>
        <img class="ww-cool-receipt-img" src="<?= e($txn["receipt_path"]) ?>" alt="Receipt for <?= e($txn["title"]) ?>">
      <?php else: ?>
        <div class="empty-state py-5"><div class="empty-state-icon mb-2"><i class="bi bi-receipt"></i></div>
          <div class="fw-semibold">No receipt attached yet.</div><div>Upload a photo and it will show here.</div></div>
      <?php endif; ?>
    </article></div>
  </section>
</main>
<?php include __DIR__ . "/partials/_footer.php"; ?>
<?php include __DIR__ . "/partials/_scripts.php"; ?>
</body>
</html>
