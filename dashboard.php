<?php
require_once __DIR__ . "/partials/_app.php";
require_once __DIR__ . "/partials/_cool.php";
ww_cool_setup($conn);

// Magic Quick Add (Cool Pack): "500 chai", "salary 80000", ...
if ($_SERVER["REQUEST_METHOD"] === "POST" && ($_POST["action"] ?? "") === "quick_add") {
    csrf_check();
    $parsed = ww_cool_quick_parse((string) ($_POST["quick_text"] ?? ""));
    if (isset($parsed["error"])) {
        flash_set("error", $parsed["error"]);
    } elseif (empty($accounts)) {
        flash_set("error", "Add an account on the Wallet page first, then Quick Add can save to it.");
    } else {
        db_exec($conn, "INSERT INTO transactions (user_id, type, title, amount, category, account_id, expense_date, expense_time) VALUES (?,?,?,?,?,?,?,?)",
            "issdsiss", [$userId, $parsed["type"], $parsed["title"], $parsed["amount"], $parsed["category"],
                (int) $accounts[0]["sno"], date("Y-m-d"), date("H:i:s")]);
        flash_set("success", "Added " . $parsed["title"] . " · " . money_plain($parsed["amount"]) . " (" . $parsed["category"] . ").");
    }
    redirect("dashboard.php" . qs());
}

$period = $_GET["period"] ?? "this_month";
if (!isset(period_options()[$period])) { $period = "this_month"; }
$flowRange = ($_GET["flow_range"] ?? "year") === "last7" ? "last7" : "year";
$flowAccount = (int) ($_GET["flow_account"] ?? 0); if (!isset($accountMap[$flowAccount])) { $flowAccount = 0; }
$txnAccount = (int) ($_GET["txn_account"] ?? 0); if (!isset($accountMap[$txnAccount])) { $txnAccount = 0; }
$R = period_range($period);

// Summary cards.
$income = sum_type($conn, $userId, "income", $R["start"], $R["end"]);
$expense = sum_type($conn, $userId, "expense", $R["start"], $R["end"]);
$prevIncome = $R["prev_start"] ? sum_type($conn, $userId, "income", $R["prev_start"], $R["prev_end"]) : null;
$prevExpense = $R["prev_start"] ? sum_type($conn, $userId, "expense", $R["prev_start"], $R["prev_end"]) : null;
$opening = (float) db_value($conn, "SELECT COALESCE(SUM(opening_balance),0) FROM accounts WHERE user_id=?", "i", [$userId]);
$balance = $opening + sum_type($conn, $userId, "income", "1970-01-01", "2999-12-31") - sum_type($conn, $userId, "expense", "1970-01-01", "2999-12-31");
$dayBefore = date("Y-m-d", strtotime($R["start"] . " -1 day"));
$balStart = $R["prev_start"] ? $opening + sum_type($conn, $userId, "income", "1970-01-01", $dayBefore) - sum_type($conn, $userId, "expense", "1970-01-01", $dayBefore) : null;
$balEnd = $R["prev_start"] ? $opening + sum_type($conn, $userId, "income", "1970-01-01", min($R["end"], date("Y-m-d"))) - sum_type($conn, $userId, "expense", "1970-01-01", min($R["end"], date("Y-m-d"))) : null;
$savings = (float) db_value($conn, "SELECT COALESCE(SUM(amount),0) FROM goal_deposits WHERE user_id=?", "i", [$userId]);
$savStart = $R["prev_start"] ? (float) db_value($conn, "SELECT COALESCE(SUM(amount),0) FROM goal_deposits WHERE user_id=? AND DATE(created_at) < ?", "is", [$userId, $R["start"]]) : null;
$savEnd = $R["prev_start"] ? (float) db_value($conn, "SELECT COALESCE(SUM(amount),0) FROM goal_deposits WHERE user_id=? AND DATE(created_at) <= ?", "is", [$userId, $R["end"]]) : null;

// Money flow, budget breakdown, transactions, goals.
$months = get_flow_data($conn, $userId, $flowRange, $flowAccount);
$cats = db_rows($conn, "SELECT category, SUM(amount) AS total FROM transactions WHERE user_id=? AND type='expense' AND expense_date BETWEEN ? AND ? GROUP BY category ORDER BY total DESC", "iss", [$userId, $R["start"], $R["end"]]);
$slices = []; $rest = 0.0;
foreach ($cats as $i => $c) { if ($i < 5) { $slices[] = ["name" => $c["category"], "total" => (float) $c["total"]]; } else { $rest += (float) $c["total"]; } }
if ($rest > 0) { $slices[] = ["name" => "Others", "total" => $rest]; }
$ringR = 44.5; $ringC = 2 * M_PI * $ringR; $cursor = 0.0;
foreach ($slices as $i => $sl) {
    $share = $expense > 0 ? $sl["total"] / $expense * 100 : 0;
    $slices[$i]["share"] = $share; $slices[$i]["color"] = WW_PALETTE[$i % count(WW_PALETTE)];
    $slices[$i]["len"] = max(0.01, $share / 100 * $ringC - 14); $slices[$i]["off"] = $cursor / 100 * $ringC + 7;
    $cursor += $share;
}

$sql = "SELECT t.sno, t.title, t.amount, t.type, t.category, t.expense_date, t.expense_time, a.name, a.last4 FROM transactions t LEFT JOIN accounts a ON a.sno = t.account_id WHERE t.user_id=? AND t.expense_date BETWEEN ? AND ?";
$types = "iss"; $params = [$userId, $R["start"], $R["end"]];
if ($txnAccount > 0) { $sql .= " AND t.account_id=?"; $types .= "i"; $params[] = $txnAccount; }
$recent = db_rows($conn, $sql . " ORDER BY t.expense_date DESC, t.expense_time DESC, t.sno DESC LIMIT 3", $types, $params);
$goals = db_rows($conn, "SELECT g.sno, g.name, g.target_amount, COALESCE(SUM(d.amount),0) AS saved FROM goals g LEFT JOIN goal_deposits d ON d.goal_id=g.sno WHERE g.user_id=? GROUP BY g.sno, g.name, g.target_amount ORDER BY g.sno DESC LIMIT 3", "i", [$userId]);
$goalTargetTotal = (float) db_value($conn, "SELECT COALESCE(SUM(target_amount),0) FROM goals WHERE user_id=?", "i", [$userId]);

$on = fn($k) => in_array($k, $enabledWidgets, true);
$accountOptions = [0 => "All accounts"]; foreach ($accounts as $a) { $accountOptions[$a["sno"]] = account_label($a); }
$heading = "Welcome back, " . mb_strtoupper(mb_substr($username, 0, 1, "UTF-8"), "UTF-8") . mb_substr($username, 1, null, "UTF-8") . "!";
$subheading = "It is the best time to manage your finances.";
$pageTitle = "Dashboard"; $modalRedirect = "dashboard.php" . qs();
include __DIR__ . "/partials/_head.php"; ?>
<body>
<?php include __DIR__ . "/partials/_nav.php"; ?>
<main class="app-main">
  <?php include __DIR__ . "/partials/_topbar.php"; ?>

  <div class="toolbar">
    <div class="d-flex align-items-center gap-2">
      <span class="icon-btn static" aria-hidden="true"><i class="bi bi-calendar3"></i></span>
      <div class="dropdown">
        <button class="pill-btn" type="button" data-bs-toggle="dropdown" aria-expanded="false"><?= e(period_options()[$period]) ?></button>
        <ul class="dropdown-menu"><?php foreach (period_options() as $k => $label): ?><li><a class="dropdown-item <?= $k === $period ? "active" : "" ?>" href="<?= e(qs(["period" => $k])) ?>"><?= e($label) ?></a></li><?php endforeach; ?></ul>
      </div>
    </div>
    <div class="d-flex flex-wrap align-items-center gap-2">
      <button class="pill-btn" type="button" data-bs-toggle="modal" data-bs-target="#widgetsModal"><i class="bi bi-grid me-2"></i>Manage widgets</button>
      <button class="pill-btn primary" type="button" data-bs-toggle="modal" data-bs-target="#widgetsModal"><i class="bi bi-plus-lg me-2"></i>Add new widget</button>
    </div>
  </div>

  <?php ww_cool_dashboard_section($conn, $userId); ?>

  <?php if ($on("stats")): ?>
  <section class="row g-3 mb-3" aria-label="Summary">
    <div class="col-6 col-lg-3"><article class="stat-card"><div class="stat-top"><span class="stat-title">Total balance</span><a class="stat-go" href="wallet.php" aria-label="Open wallet"><i class="bi bi-arrow-up-right"></i></a></div>
      <div class="stat-value"><?= money($balance) ?></div><div class="stat-foot"><?= pct_badge($balEnd, $balStart, true, $R["vs"]) ?></div></article></div>
    <div class="col-6 col-lg-3"><article class="stat-card"><div class="stat-top"><span class="stat-title">Income</span><a class="stat-go" href="transactions.php?type=income" aria-label="View income"><i class="bi bi-arrow-up-right"></i></a></div>
      <div class="stat-value"><?= money($income) ?></div><div class="stat-foot"><?= pct_badge($income, $prevIncome, true, $R["vs"]) ?></div></article></div>
    <div class="col-6 col-lg-3"><article class="stat-card"><div class="stat-top"><span class="stat-title">Expense</span><a class="stat-go" href="transactions.php?type=expense" aria-label="View expenses"><i class="bi bi-arrow-up-right"></i></a></div>
      <div class="stat-value"><?= money($expense) ?></div><div class="stat-foot"><?= pct_badge($expense, $prevExpense, false, $R["vs"]) ?></div></article></div>
    <div class="col-6 col-lg-3"><article class="stat-card"><div class="stat-top"><span class="stat-title">Total savings</span><a class="stat-go" href="goals.php" aria-label="View goals"><i class="bi bi-arrow-up-right"></i></a></div>
      <div class="stat-value"><?= money($savings) ?></div><div class="stat-foot"><?= pct_badge($savEnd, $savStart, true, $R["vs"]) ?></div></article></div>
  </section>
  <?php endif; ?>

  <?php if ($on("flow") || $on("budget")): ?>
  <section class="row g-3 mb-3">
    <?php if ($on("flow")): ?>
    <div class="<?= $on("budget") ? "col-lg-8" : "col-12" ?>"><article class="card-ww ww-cool-flow-card">
      <div class="card-head">
        <h2>Money flow</h2>
        <div class="d-flex flex-wrap align-items-center gap-3">
          <span class="legend"><i class="dot"></i>Income</span><span class="legend"><i class="dot light"></i>Expense</span>
          <?= select_filter("flow_account", $accountOptions, $flowAccount) ?>
          <?= select_filter("flow_range", ["year" => "This year", "last7" => "Last 7 months"], $flowRange) ?>
        </div>
      </div>
      <?= render_flow_chart($months) ?>
      <?php $netKept = $income - $expense; $topSlice = $slices[0] ?? null; ?>
      <div class="ww-cool-flow-summary">
        <div class="ww-cool-flow-summary-title">Period summary · <?= e(period_options()[$period]) ?></div>
        <div class="ww-cool-flow-stats">
          <div class="ww-cool-flow-stat"><span>Income</span><strong class="pos"><?= e(money_plain($income)) ?></strong></div>
          <div class="ww-cool-flow-stat"><span>Expense</span><strong><?= e(money_plain($expense)) ?></strong></div>
          <div class="ww-cool-flow-stat"><span>Net kept</span><strong class="<?= $netKept >= 0 ? "pos" : "neg" ?>"><?= $netKept >= 0 ? "+" : "-" ?> <?= e(money_plain(abs($netKept))) ?></strong><small><?= $income > 0 ? round($netKept / $income * 100) . "% of income kept" : "add income to see your rate" ?></small></div>
          <div class="ww-cool-flow-stat"><span>Top category</span><strong><?= $topSlice ? e($topSlice["name"]) : "—" ?></strong><small><?= $topSlice ? e(money_plain($topSlice["total"])) . " · " . round($topSlice["share"]) . "% of spending" : "no expenses yet" ?></small></div>
        </div>
      </div>
    </article></div>
    <?php endif; ?>
    <?php if ($on("budget")): ?>
    <div class="<?= $on("flow") ? "col-lg-4" : "col-12" ?>"><article class="card-ww ww-cool-budget-card">
      <div class="card-head"><h2>Budget</h2><a class="stat-go" href="budget.php" aria-label="Open budgets"><i class="bi bi-arrow-up-right"></i></a></div>
      <?php if (!$slices): ?>
        <div class="empty-state"><div class="empty-state-icon mb-2"><i class="bi bi-pie-chart"></i></div><div>No expenses in this period yet.</div></div>
      <?php else: ?>
      <div class="budget-wrap">
        <ul class="budget-legend">
          <?php foreach ($slices as $s): ?><li><i class="dot" style="background:<?= e($s["color"]) ?>"></i><span class="ww-cool-legend-text"><span><?= e($s["name"]) ?></span><small class="ww-cool-legend-meta"><?= e(money_plain($s["total"])) ?> · <?= round($s["share"]) ?>%</small></span></li><?php endforeach; ?>
        </ul>
        <div class="donut-box">
          <svg class="ring" viewBox="0 0 100 100" aria-hidden="true"><g transform="rotate(-90 50 50)" fill="none" stroke-width="11" stroke-linecap="round">
            <?php foreach ($slices as $sl): if ($sl["share"] < 1) continue; ?><circle cx="50" cy="50" r="<?= $ringR ?>" stroke="<?= e($sl["color"]) ?>" stroke-dasharray="<?= round($sl["len"], 3) ?> <?= round($ringC, 3) ?>" stroke-dashoffset="-<?= round($sl["off"], 3) ?>"/><?php endforeach; ?>
          </g></svg>
          <div class="donut-center"><small>Total for <?= $period === "this_month" || $period === "last_month" ? "month" : "period" ?></small><strong><?= money($expense) ?></strong></div>
          <?php $tipSlice = end($slices); ?><div class="donut-tip"><?= round($tipSlice["share"]) ?>%<br><strong><?= e(money_plain($tipSlice["total"])) ?></strong></div>
        </div>
      </div>
      <?php endif; ?>
    </article></div>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if ($on("transactions") || $on("goals")): ?>
  <section class="row g-3">
    <?php if ($on("transactions")): ?>
    <div class="<?= $on("goals") ? "col-lg-8" : "col-12" ?>"><article class="card-ww ww-cool-recent-card">
      <div class="card-head">
        <h2>Recent transactions</h2>
        <div class="d-flex flex-wrap align-items-center gap-2">
          <?= select_filter("txn_account", $accountOptions, $txnAccount) ?>
          <a class="pill-btn sm" href="transactions.php">See all <i class="bi bi-chevron-right ms-1 small"></i></a>
          <button class="pill-btn sm primary" type="button" data-bs-toggle="modal" data-bs-target="#txnModal"><i class="bi bi-plus-lg me-1"></i>Add</button>
        </div>
      </div>
      <div class="table-responsive">
        <table class="table align-middle">
          <thead><tr><th>DATE</th><th>AMOUNT</th><th>PAYMENT NAME</th><th>METHOD</th><th>CATEGORY</th><th class="text-end"><span class="visually-hidden">Actions</span></th></tr></thead>
          <tbody>
          <?php if (!$recent): ?>
            <tr><td colspan="6"><div class="empty-state"><div class="empty-state-icon mb-2"><i class="bi bi-receipt"></i></div><div class="fw-semibold">No transactions in this period.</div><div>Use “Add” to record your first one.</div></div></td></tr>
          <?php else: foreach ($recent as $t): ?>
            <tr>
              <td class="text-nowrap"><?= date("d M H:i", strtotime($t["expense_date"] . " " . $t["expense_time"])) ?></td>
              <td class="amount-cell <?= $t["type"] === "income" ? "pos" : "" ?>"><?= $t["type"] === "income" ? "+" : "-" ?> <?= e(money_plain($t["amount"])) ?></td>
              <td><span class="tx-title"><span class="tx-avatar"><i class="bi bi-<?= e(category_icon($t["category"])) ?>"></i></span><?= e($t["title"]) ?></span></td>
              <td class="text-nowrap"><?= e(account_label(["name" => $t["name"] ?? "—", "last4" => $t["last4"] ?? ""])) ?></td>
              <td><?= e($t["category"]) ?></td>
              <td class="text-end text-nowrap">
                <a class="expense-action me-1" href="edit.php?id=<?= (int) $t["sno"] ?>" data-bs-toggle="tooltip" data-bs-title="Edit" aria-label="Edit transaction"><i class="bi bi-pencil"></i></a>
                <form class="d-inline" method="post" action="delete.php" onsubmit="return confirm('Delete this transaction?');"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $t["sno"] ?>"><input type="hidden" name="redirect" value="<?= e("dashboard.php" . qs()) ?>"><button class="expense-action delete" type="submit" data-bs-toggle="tooltip" data-bs-title="Delete" aria-label="Delete transaction"><i class="bi bi-trash"></i></button></form>
              </td>
            </tr>
          <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
      <div class="ww-cool-card-foot ww-cool-recent-foot">
        <span>Showing the latest <?= count($recent) ?> · net this period <strong class="<?= $income - $expense >= 0 ? "pos" : "neg" ?>"><?= $income - $expense >= 0 ? "+" : "-" ?> <?= e(money_plain(abs($income - $expense))) ?></strong></span>
        <a href="transactions.php">See all transactions <i class="bi bi-arrow-right"></i></a>
      </div>
    </article></div>
    <?php endif; ?>
    <?php if ($on("goals")): ?>
    <div class="<?= $on("transactions") ? "col-lg-4" : "col-12" ?>"><article class="card-ww ww-cool-goals-card">
      <div class="card-head"><h2>Saving goals</h2><a class="stat-go" href="goals.php" aria-label="Open goals"><i class="bi bi-arrow-up-right"></i></a></div>
      <?php if (!$goals): ?>
        <div class="empty-state"><div class="empty-state-icon mb-2"><i class="bi bi-bullseye"></i></div><div class="mb-3">Set a target and watch it grow.</div><a class="btn btn-success btn-sm" href="goals.php">Create a goal</a></div>
      <?php else: foreach ($goals as $g): $pct = $g["target_amount"] > 0 ? min(100, round($g["saved"] / $g["target_amount"] * 100)) : 0; ?>
        <div class="goal-row">
          <div class="goal-line"><span><?= e($g["name"]) ?></span><span class="goal-target"><?= e(money_plain($g["target_amount"])) ?></span></div>
          <div class="goal-track"><div class="goal-fill" style="width:<?= max($pct, 4) ?>%"><?= $pct ?>%</div></div>
        </div>
      <?php endforeach; endif; ?>
      <?php if ($goals): $goalPct = $goalTargetTotal > 0 ? min(100, round($savings / $goalTargetTotal * 100)) : 0; ?>
      <div class="ww-cool-card-foot ww-cool-goals-summary">
        <div class="ww-cool-part-head"><span>All goals</span><span><?= $goalPct ?>%</span></div>
        <div class="meter"><div style="width:<?= max($goalPct, 3) ?>%"></div></div>
        <div class="ww-cool-part-note mt-1"><?= e(money_plain($savings)) ?> saved of <?= e(money_plain($goalTargetTotal)) ?> target</div>
      </div>
      <?php endif; ?>
    </article></div>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if (!$enabledWidgets): ?>
    <div class="card-ww text-center py-5"><div class="empty-state-icon mb-2"><i class="bi bi-grid"></i></div><p class="mb-3">All widgets are hidden.</p><button class="btn btn-success" data-bs-toggle="modal" data-bs-target="#widgetsModal">Add a widget</button></div>
  <?php endif; ?>
</main>

<div class="modal fade" id="widgetsModal" tabindex="-1" aria-labelledby="widgetsLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content" method="post" action="settings.php">
      <div class="modal-header"><h2 class="modal-title h5" id="widgetsLabel">Manage widgets</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
      <div class="modal-body">
        <?= csrf_field() ?><input type="hidden" name="action" value="widgets"><input type="hidden" name="redirect" value="<?= e("dashboard.php" . qs()) ?>">
        <p class="text-secondary small">Choose which widgets appear on your dashboard.</p>
        <?php foreach (WW_WIDGETS as $key => $label): ?>
          <div class="form-check form-switch widget-switch"><input class="form-check-input" type="checkbox" role="switch" name="widgets[]" value="<?= e($key) ?>" id="w-<?= e($key) ?>" <?= $on($key) ? "checked" : "" ?>><label class="form-check-label" for="w-<?= e($key) ?>"><?= e($label) ?></label></div>
        <?php endforeach; ?>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success">Save widgets</button></div>
    </form>
  </div>
</div>
<?php include __DIR__ . "/partials/_txn_modal.php"; ?>
<?php include __DIR__ . "/partials/_footer.php"; ?>
<?php include __DIR__ . "/partials/_scripts.php"; ?>
</body>
</html>
