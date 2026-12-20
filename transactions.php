<?php
require_once __DIR__ . "/partials/_app.php";

// Add a transaction (from the modal on any page).
if ($_SERVER["REQUEST_METHOD"] === "POST" && ($_POST["action"] ?? "") === "add") {
    csrf_check();
    [$err, $d] = validate_transaction($conn, $userId, $_POST);
    if ($err === "") {
        db_exec($conn, "INSERT INTO transactions (user_id, type, title, amount, category, account_id, expense_date, expense_time) VALUES (?,?,?,?,?,?,?,?)", "issdsiss",
            [$userId, $d["type"], $d["title"], $d["amount"], $d["category"], $d["account_id"], $d["expense_date"], $d["expense_time"]]);
        flash_set("success", ($d["type"] === "income" ? "Income" : "Expense") . " added successfully.");
    } else { flash_set("error", $err); }
    redirect(safe_back("transactions.php"));
}
if ($_SERVER["REQUEST_METHOD"] === "POST" && ($_POST["action"] ?? "") === "import_csv") {
    csrf_check();
    $file = $_FILES["csv_file"] ?? null;
    if (!is_array($file) || ($file["error"] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        flash_set("error", "Choose a CSV file to import.");
    } else {
        $handle = fopen($file["tmp_name"], "r");
        $header = $handle ? fgetcsv($handle) : false;
        $imported = 0; $skipped = 0;
        if ($header) {
            $header = array_map(fn($v) => strtolower(trim((string) $v)), $header);
            $aliases = [
                "title" => ["title", "name", "description", "payment name", "merchant"],
                "amount" => ["amount", "value"],
                "date" => ["date", "expense_date", "transaction date"],
                "type" => ["type", "transaction type"],
                "category" => ["category"],
            ];
            $col = [];
            foreach ($aliases as $key => $names) {
                foreach ($names as $name) { $index = array_search($name, $header, true); if ($index !== false) { $col[$key] = $index; break; } }
            }
            while (($row = fgetcsv($handle)) !== false) {
                $title = trim((string) ($row[$col["title"] ?? -1] ?? ""));
                $amountText = trim((string) ($row[$col["amount"] ?? -1] ?? ""));
                $date = trim((string) ($row[$col["date"] ?? -1] ?? ""));
                $typeText = strtolower(trim((string) ($row[$col["type"] ?? -1] ?? "expense")));
                $type = $typeText === "income" || $typeText === "credit" ? "income" : "expense";
                $categoryText = trim((string) ($row[$col["category"] ?? -1] ?? ""));
                $categoryMap = $type === "income" ? WW_INCOME_CATEGORIES : WW_EXPENSE_CATEGORIES;
                $category = isset($categoryMap[$categoryText]) ? $categoryText : ($type === "income" ? "Other income" : "Other");
                $pd = DateTime::createFromFormat("Y-m-d", $date);
                if ($title === "" || !is_numeric($amountText) || (float) $amountText <= 0 || !$pd) {
                    $skipped++;
                    continue;
                }
                db_exec($conn, "INSERT INTO transactions (user_id,type,title,amount,category,account_id,expense_date,expense_time) VALUES (?,?,?,?,?,?,?,?)", "issdsiss", [$userId, $type, $title, round((float) $amountText, 2), $category, (int) $accounts[0]["sno"], $pd->format("Y-m-d"), "12:00:00"]);
                $imported++;
            }
        } else { $skipped++; }
        if ($handle) fclose($handle);
        flash_set($imported ? "success" : "error", $imported . " transaction" . ($imported === 1 ? "" : "s") . " imported." . ($skipped ? " " . $skipped . " row" . ($skipped === 1 ? "" : "s") . " skipped." : ""));
    }
    redirect("transactions.php");
}

// Filters.
$q = trim((string) ($_GET["q"] ?? ""));
$type = in_array($_GET["type"] ?? "", ["income", "expense"], true) ? $_GET["type"] : "";
$category = array_key_exists($_GET["category"] ?? "", all_categories()) ? $_GET["category"] : "";
$accountF = (int) ($_GET["account"] ?? 0); if (!isset($accountMap[$accountF])) { $accountF = 0; }
$date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET["date"] ?? "") ? $_GET["date"] : "";
$where = ["t.user_id = ?"]; $types = "i"; $params = [$userId];
if ($q !== "") { $like = "%" . addcslashes($q, "%_\\") . "%"; $where[] = "(t.title LIKE ? OR t.category LIKE ?)"; $types .= "ss"; array_push($params, $like, $like); }
if ($type !== "") { $where[] = "t.type = ?"; $types .= "s"; $params[] = $type; }
if ($category !== "") { $where[] = "t.category = ?"; $types .= "s"; $params[] = $category; }
if ($accountF > 0) { $where[] = "t.account_id = ?"; $types .= "i"; $params[] = $accountF; }
if ($date !== "") { $where[] = "t.expense_date = ?"; $types .= "s"; $params[] = $date; }
$whereSql = implode(" AND ", $where);

$sum = db_row($conn, "SELECT COUNT(*) AS cnt, COALESCE(SUM(CASE WHEN t.type='income' THEN t.amount END),0) AS inc, COALESCE(SUM(CASE WHEN t.type='expense' THEN t.amount END),0) AS outc FROM transactions t WHERE $whereSql", $types, $params);
$perPage = 15; $pages = max(1, (int) ceil($sum["cnt"] / $perPage));
$page = min($pages, max(1, (int) ($_GET["page"] ?? 1)));
$rows = db_rows($conn, "SELECT t.sno, t.title, t.amount, t.type, t.category, t.expense_date, t.expense_time, a.name, a.last4 FROM transactions t LEFT JOIN accounts a ON a.sno = t.account_id WHERE $whereSql ORDER BY t.expense_date DESC, t.expense_time DESC, t.sno DESC LIMIT $perPage OFFSET " . (($page - 1) * $perPage), $types, $params);
$filtered = $q !== "" || $type !== "" || $category !== "" || $accountF > 0 || $date !== "";

$heading = "Transactions"; $subheading = "Every rupee in and out, in one place.";
$pageTitle = "Transactions"; $modalRedirect = "transactions.php" . qs();
include __DIR__ . "/partials/_head.php"; ?>
<body>
<?php include __DIR__ . "/partials/_nav.php"; ?>
<main class="app-main">
  <?php include __DIR__ . "/partials/_topbar.php"; ?>
  <div class="toolbar">
    <div class="text-secondary small"><?= (int) $sum["cnt"] ?> transaction<?= $sum["cnt"] == 1 ? "" : "s" ?><?= $filtered ? " match your filters" : "" ?></div>
    <div class="d-flex gap-2">
      <a class="pill-btn" href="export_pdf.php"><i class="bi bi-file-earmark-pdf me-2"></i>PDF report</a>
      <a class="pill-btn" href="export.php"><i class="bi bi-download me-2"></i>Export CSV</a>
      <button class="pill-btn" type="button" data-bs-toggle="modal" data-bs-target="#csvImportModal"><i class="bi bi-upload me-2"></i>Import CSV</button>
      <button class="pill-btn primary" type="button" data-bs-toggle="modal" data-bs-target="#txnModal"><i class="bi bi-plus-lg me-2"></i>Add transaction</button>
    </div>
  </div>

  <section class="row g-3 mb-3">
    <div class="col-md-4"><article class="stat-card slim"><span class="stat-title">Income</span><div class="stat-value sm pos"><?= money($sum["inc"]) ?></div></article></div>
    <div class="col-md-4"><article class="stat-card slim"><span class="stat-title">Expense</span><div class="stat-value sm"><?= money($sum["outc"]) ?></div></article></div>
    <div class="col-md-4"><article class="stat-card slim"><span class="stat-title">Net</span><div class="stat-value sm <?= $sum["inc"] - $sum["outc"] >= 0 ? "pos" : "neg" ?>"><?= money($sum["inc"] - $sum["outc"]) ?></div></article></div>
  </section>

  <article class="card-ww">
    <form method="get" class="filters row g-2 mb-3">
      <div class="col-lg-3"><input class="form-control" type="search" name="q" value="<?= e($q) ?>" placeholder="Search name or category" aria-label="Search"></div>
      <div class="col-6 col-lg-2"><select class="form-select" name="type" aria-label="Type"><option value="">All types</option><option value="income" <?= $type === "income" ? "selected" : "" ?>>Income</option><option value="expense" <?= $type === "expense" ? "selected" : "" ?>>Expense</option></select></div>
      <div class="col-6 col-lg-2"><select class="form-select" name="category" aria-label="Category"><option value="">All categories</option><?php foreach (all_categories() as $c => $i): ?><option <?= $category === $c ? "selected" : "" ?>><?= e($c) ?></option><?php endforeach; ?></select></div>
      <div class="col-6 col-lg-2"><select class="form-select" name="account" aria-label="Account"><option value="0">All accounts</option><?php foreach ($accounts as $a): ?><option value="<?= (int) $a["sno"] ?>" <?= $accountF == $a["sno"] ? "selected" : "" ?>><?= e(account_label($a)) ?></option><?php endforeach; ?></select></div>
      <div class="col-6 col-lg-3"><input class="form-control" type="date" name="date" value="<?= e($date) ?>" aria-label="Transaction date"></div>
      <div class="col-12 d-flex gap-2"><button class="btn btn-success btn-sm px-4" type="submit">Apply filters</button><?php if ($filtered): ?><a class="btn btn-light btn-sm px-4" href="transactions.php">Clear</a><?php endif; ?></div>
    </form>
    <div class="table-responsive">
      <table class="table align-middle">
        <thead><tr><th>DATE</th><th>AMOUNT</th><th>PAYMENT NAME</th><th>METHOD</th><th>CATEGORY</th><th class="text-end"><span class="visually-hidden">Actions</span></th></tr></thead>
        <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="6"><div class="empty-state"><div class="empty-state-icon mb-2"><i class="bi bi-receipt"></i></div><div class="fw-semibold"><?= $filtered ? "Nothing matches those filters." : "No transactions yet." ?></div><div><?= $filtered ? "Try clearing a filter." : "Add your first transaction to get started." ?></div></div></td></tr>
        <?php else: foreach ($rows as $t): ?>
          <tr>
            <td class="text-nowrap"><?= date("d M Y, H:i", strtotime($t["expense_date"] . " " . $t["expense_time"])) ?></td>
            <td class="amount-cell <?= $t["type"] === "income" ? "pos" : "" ?>"><?= $t["type"] === "income" ? "+" : "-" ?> <?= e(money_plain($t["amount"])) ?></td>
            <td><span class="tx-title"><span class="tx-avatar"><i class="bi bi-<?= e(category_icon($t["category"])) ?>"></i></span><?= e($t["title"]) ?></span></td>
            <td class="text-nowrap"><?= e(account_label(["name" => $t["name"] ?? "—", "last4" => $t["last4"] ?? ""])) ?></td>
            <td><?= e($t["category"]) ?></td>
            <td class="text-end text-nowrap">
              <a class="expense-action me-1" href="receipt.php?id=<?= (int) $t["sno"] ?>" data-bs-toggle="tooltip" data-bs-title="Receipt" aria-label="Receipt for transaction"><i class="bi bi-receipt"></i></a>
              <a class="expense-action me-1" href="edit.php?id=<?= (int) $t["sno"] ?>" data-bs-toggle="tooltip" data-bs-title="Edit" aria-label="Edit transaction"><i class="bi bi-pencil"></i></a>
              <form class="d-inline" method="post" action="delete.php" onsubmit="return confirm('Delete this transaction?');"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $t["sno"] ?>"><input type="hidden" name="redirect" value="<?= e("transactions.php" . qs()) ?>"><button class="expense-action delete" type="submit" data-bs-toggle="tooltip" data-bs-title="Delete" aria-label="Delete transaction"><i class="bi bi-trash"></i></button></form>
            </td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
    <?php if ($pages > 1): ?>
    <nav class="pager" aria-label="Pages">
      <a class="pill-btn sm <?= $page <= 1 ? "disabled" : "" ?>" href="<?= e(qs(["page" => $page - 1])) ?>"><i class="bi bi-chevron-left"></i> Prev</a>
      <span class="small text-secondary">Page <?= $page ?> of <?= $pages ?></span>
      <a class="pill-btn sm <?= $page >= $pages ? "disabled" : "" ?>" href="<?= e(qs(["page" => $page + 1])) ?>">Next <i class="bi bi-chevron-right"></i></a>
    </nav>
    <?php endif; ?>
  </article>
</main>
<div class="modal fade" id="csvImportModal" tabindex="-1" aria-labelledby="csvImportLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered"><form class="modal-content" method="post" enctype="multipart/form-data">
    <div class="modal-header"><h2 class="modal-title h5" id="csvImportLabel">Import CSV transactions</h2><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <div class="modal-body"><?= csrf_field() ?><input type="hidden" name="action" value="import_csv">
      <div class="mb-3"><label class="form-label" for="csv-file">CSV file</label><input class="form-control" id="csv-file" type="file" name="csv_file" accept=".csv,text/csv" required></div>
      <p class="form-text mb-0">Expected headers: <strong>title, amount, date</strong>. Optional headers: <strong>type, category</strong>. Imported rows use your first account. Dates should be YYYY-MM-DD.</p>
    </div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-success" type="submit"><i class="bi bi-upload me-2"></i>Import</button></div>
  </form></div>
</div>
<?php include __DIR__ . "/partials/_txn_modal.php"; ?>
<?php include __DIR__ . "/partials/_footer.php"; ?>
<?php include __DIR__ . "/partials/_scripts.php"; ?>
</body>
</html>
