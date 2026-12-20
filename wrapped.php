<?php
require_once __DIR__ . "/partials/_app.php";
require_once __DIR__ . "/partials/_cool.php";
ww_cool_setup($conn);

$monthParam = (string) ($_GET["month"] ?? date("Y-m"));
$monthDate = DateTime::createFromFormat("!Y-m", $monthParam);
if (!$monthDate || $monthDate->format("Y-m") !== $monthParam || $monthParam > date("Y-m")) {
    $monthDate = new DateTime("first day of this month");
}
$monthStart = $monthDate->format("Y-m-01");
$monthEnd = $monthDate->format("Y-m-t");
$prevStart = date("Y-m-01", strtotime($monthStart . " -1 month"));
$prevEnd = date("Y-m-t", strtotime($prevStart));
$prevMonth = date("Y-m", strtotime($prevStart));
$nextMonth = date("Y-m", strtotime($monthStart . " +1 month"));

$income = sum_type($conn, $userId, "income", $monthStart, $monthEnd);
$expense = sum_type($conn, $userId, "expense", $monthStart, $monthEnd);
$saved = $income - $expense;
$rate = $income > 0 ? $saved / $income * 100 : null;
$prevIncome = sum_type($conn, $userId, "income", $prevStart, $prevEnd);
$prevExpense = sum_type($conn, $userId, "expense", $prevStart, $prevEnd);
$prevSaved = $prevIncome - $prevExpense;

$topCategory = db_row($conn,
    "SELECT category, SUM(amount) AS total, COUNT(*) AS n FROM transactions
     WHERE user_id=? AND type='expense' AND expense_date BETWEEN ? AND ?
     GROUP BY category ORDER BY total DESC LIMIT 1", "iss", [$userId, $monthStart, $monthEnd]);
$biggest = db_row($conn,
    "SELECT title, amount, category, expense_date FROM transactions
     WHERE user_id=? AND type='expense' AND expense_date BETWEEN ? AND ?
     ORDER BY amount DESC LIMIT 1", "iss", [$userId, $monthStart, $monthEnd]);
$mostFrequent = db_row($conn,
    "SELECT title, category, COUNT(*) AS n, SUM(amount) AS total FROM transactions
     WHERE user_id=? AND type='expense' AND expense_date BETWEEN ? AND ?
     GROUP BY title, category ORDER BY n DESC, total DESC LIMIT 1", "iss", [$userId, $monthStart, $monthEnd]);
$count = (int) db_value($conn,
    "SELECT COUNT(*) FROM transactions WHERE user_id=? AND expense_date BETWEEN ? AND ?",
    "iss", [$userId, $monthStart, $monthEnd]);
$health = ww_cool_health($conn, $userId, $monthStart);
$sb = ww_cool_streak_badges($conn, $userId);
$earnedBadges = array_values(array_filter($sb["badges"], fn($b) => $b["earned"]));

$vs = function (float $now, float $before): string {
    if ($before == 0) { return $now == 0 ? "same as last month" : "new this month"; }
    $pct = ($now - $before) / abs($before) * 100;
    return ($pct >= 0 ? "+" : "") . number_format($pct, 1) . "% vs last month";
};

$heading = "Monthly Wrapped"; $subheading = "Your month in money, on one card.";
$pageTitle = "Monthly Wrapped";
include __DIR__ . "/partials/_head.php"; ?>
<body>
<?php include __DIR__ . "/partials/_nav.php"; ?>
<main class="app-main">
  <?php include __DIR__ . "/partials/_topbar.php"; ?>
  <?= ww_cool_css() ?>
  <?= ww_cool_toolbar("wrapped") ?>

  <div class="toolbar ww-cool-no-print">
    <form method="get" class="d-flex flex-wrap gap-2 align-items-center">
      <label class="form-label mb-0" for="w-month">Month</label>
      <input class="form-control" style="width:auto;min-height:42px" id="w-month" type="month" name="month"
        value="<?= e($monthDate->format("Y-m")) ?>" max="<?= date("Y-m") ?>">
      <button class="btn btn-success" style="min-height:42px" type="submit">Show</button>
      <a class="pill-btn" href="wrapped.php?month=<?= e($prevMonth) ?>"><i class="bi bi-chevron-left"></i> Prev</a>
      <?php if ($nextMonth <= date("Y-m")): ?><a class="pill-btn" href="wrapped.php?month=<?= e($nextMonth) ?>">Next <i class="bi bi-chevron-right"></i></a><?php endif; ?>
    </form>
    <button class="pill-btn primary" type="button" onclick="window.print()"><i class="bi bi-printer me-2"></i>Print / save PDF</button>
  </div>

  <article class="ww-cool-wrapped" id="ww-wrapped-card">
    <div class="text-secondary small fw-semibold"><i class="bi bi-wallet2 me-1"></i>WalletWise Wrapped · <?= e($username) ?></div>
    <h2><?= date("F Y", strtotime($monthStart)) ?> in money</h2>

    <?php if ($count === 0): ?>
      <div class="empty-state py-4"><div class="empty-state-icon mb-2"><i class="bi bi-gift"></i></div>
        <div class="fw-semibold">Nothing recorded in <?= date("F Y", strtotime($monthStart)) ?> yet.</div>
        <div>Add transactions and your Wrapped card will fill itself in.</div></div>
    <?php else: ?>
    <div class="ww-cool-stats">
      <div class="ww-cool-stat"><span>Income</span><strong><?= e(money_plain($income)) ?></strong><br><small><?= e($vs($income, $prevIncome)) ?></small></div>
      <div class="ww-cool-stat"><span>Spent</span><strong><?= e(money_plain($expense)) ?></strong><br><small><?= e($vs($expense, $prevExpense)) ?></small></div>
      <div class="ww-cool-stat"><span>Saved</span><strong><?= e(money_plain($saved)) ?></strong><br><small><?= $rate === null ? "add income to see your rate" : number_format($rate, 1) . "% of income kept" ?></small></div>
      <div class="ww-cool-stat"><span>Money health</span><strong><?= (int) $health["score"] ?>/100</strong><br><small><?= e($health["label"]) ?></small></div>
      <div class="ww-cool-stat"><span>Top category</span><strong><?= $topCategory ? e($topCategory["category"]) : "—" ?></strong><br>
        <small><?= $topCategory ? e(money_plain($topCategory["total"])) . " · " . (int) $topCategory["n"] . " purchases" : "no expenses" ?></small></div>
      <div class="ww-cool-stat"><span>Biggest expense</span><strong><?= $biggest ? e(money_plain($biggest["amount"])) : "—" ?></strong><br>
        <small><?= $biggest ? e($biggest["title"]) . " · " . date("d M", strtotime($biggest["expense_date"])) : "no expenses" ?></small></div>
      <div class="ww-cool-stat"><span>Most frequent</span><strong><?= $mostFrequent ? e($mostFrequent["title"]) : "—" ?></strong><br>
        <small><?= $mostFrequent ? (int) $mostFrequent["n"] . " times · " . e(money_plain($mostFrequent["total"])) . " total" : "no expenses" ?></small></div>
      <div class="ww-cool-stat"><span>Transactions</span><strong><?= $count ?></strong><br>
        <small>saved <?= e(money_plain($prevSaved)) ?> last month</small></div>
    </div>

    <h3 class="h6 fw-semibold mt-4">Health breakdown</h3>
    <?php foreach ($health["parts"] as $p): ?>
    <div class="ww-cool-part">
      <div class="ww-cool-part-head"><span><?= e($p["label"]) ?></span><span><?= (int) $p["score"] ?>/<?= (int) $p["max"] ?></span></div>
      <div class="ww-cool-meter"><div style="width:<?= round($p["score"] / $p["max"] * 100) ?>%"></div></div>
      <div class="ww-cool-part-note"><?= e($p["note"]) ?></div>
    </div>
    <?php endforeach; ?>

    <?php if ($earnedBadges): ?>
    <h3 class="h6 fw-semibold mt-4">Badges earned</h3>
    <div class="ww-cool-badges">
      <?php foreach ($earnedBadges as $b): ?>
      <span class="ww-cool-badge earned"><i class="bi bi-<?= e($b["icon"]) ?>"></i><?= e($b["label"]) ?></span>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <p class="ww-cool-hint mb-0 mt-3">Tracking streak: <?= (int) $sb["streak"] ?> day<?= $sb["streak"] === 1 ? "" : "s" ?> (longest <?= (int) $sb["longest"] ?>). Keep it going next month!</p>
    <?php endif; ?>
  </article>
</main>
<?php include __DIR__ . "/partials/_footer.php"; ?>
<?php include __DIR__ . "/partials/_scripts.php"; ?>
</body>
</html>
