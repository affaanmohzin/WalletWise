<?php
require_once __DIR__ . "/partials/_app.php";
require_once __DIR__ . "/partials/_cool.php";
ww_cool_setup($conn);

$monthParam = (string) ($_GET["month"] ?? date("Y-m"));
$monthDate = DateTime::createFromFormat("!Y-m", $monthParam);
if (!$monthDate || $monthDate->format("Y-m") !== $monthParam) { $monthDate = new DateTime("first day of this month"); }
$monthStart = $monthDate->format("Y-m-01");
$monthEnd = $monthDate->format("Y-m-t");
$prevMonth = date("Y-m", strtotime($monthStart . " -1 month"));
$nextMonth = date("Y-m", strtotime($monthStart . " +1 month"));

$recurring = db_rows($conn,
    "SELECT title, amount, type, category, frequency, next_due, active
     FROM recurring_transactions WHERE user_id=? AND active=1", "i", [$userId]);
$occurrences = ww_cool_occurrences($recurring, $monthStart, $monthEnd);
$byDay = [];
foreach ($occurrences as $o) { $byDay[$o["date"]][] = $o; }

$dayTotals = [];
foreach (db_rows($conn,
    "SELECT expense_date, SUM(CASE WHEN type='expense' THEN amount ELSE 0 END) AS spent,
            SUM(CASE WHEN type='income' THEN amount ELSE 0 END) AS earned
     FROM transactions WHERE user_id=? AND expense_date BETWEEN ? AND ? GROUP BY expense_date",
    "iss", [$userId, $monthStart, $monthEnd]) as $d) {
    $dayTotals[$d["expense_date"]] = $d;
}

$forecast = ww_cool_forecast($conn, $userId);
$firstWeekday = (int) date("N", strtotime($monthStart)); // 1 = Monday
$daysInMonth = (int) date("t", strtotime($monthStart));

$heading = "Bill calendar"; $subheading = "Your bills and salary, on the days they land.";
$pageTitle = "Bill calendar";
include __DIR__ . "/partials/_head.php"; ?>
<body>
<?php include __DIR__ . "/partials/_nav.php"; ?>
<main class="app-main">
  <?php include __DIR__ . "/partials/_topbar.php"; ?>
  <?= ww_cool_css() ?>
  <?= ww_cool_toolbar("calendar") ?>

  <article class="card-ww ww-cool-section mb-3">
    <div class="card-head">
      <h2><?= date("F Y", strtotime($monthStart)) ?></h2>
      <div class="d-flex gap-2">
        <a class="pill-btn sm" href="calendar.php?month=<?= e($prevMonth) ?>"><i class="bi bi-chevron-left"></i> Prev</a>
        <a class="pill-btn sm" href="calendar.php">This month</a>
        <a class="pill-btn sm" href="calendar.php?month=<?= e($nextMonth) ?>">Next <i class="bi bi-chevron-right"></i></a>
      </div>
    </div>
    <div class="ww-cool-cal-scroll">
      <div class="ww-cool-cal" role="grid" aria-label="Calendar for <?= date("F Y", strtotime($monthStart)) ?>">
        <?php foreach (["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"] as $dow): ?>
          <div class="ww-cool-cal-head"><?= $dow ?></div>
        <?php endforeach; ?>
        <?php for ($i = 1; $i < $firstWeekday; $i++): ?><div class="ww-cool-day blank"></div><?php endfor; ?>
        <?php for ($day = 1; $day <= $daysInMonth; $day++):
            $date = $monthDate->format("Y-m-") . str_pad((string) $day, 2, "0", STR_PAD_LEFT);
            $isToday = $date === date("Y-m-d");
        ?>
          <div class="ww-cool-day<?= $isToday ? " today" : "" ?>">
            <div class="ww-cool-day-num"><?= $day ?><?= $isToday ? ' <span class="pill good">Today</span>' : "" ?></div>
            <?php foreach ($byDay[$date] ?? [] as $o): ?>
              <span class="ww-cool-chip <?= $o["type"] === "income" ? "in" : "out" ?>">
                <i class="bi bi-<?= e(category_icon($o["category"])) ?>"></i>
                <?= e($o["title"]) ?><br><?= $o["type"] === "income" ? "+" : "-" ?> <?= e(money_plain($o["amount"])) ?>
              </span>
            <?php endforeach; ?>
            <?php if (isset($dayTotals[$date])): $t = $dayTotals[$date]; ?>
              <div class="ww-cool-day-total">
                <?php if ((float) $t["spent"] > 0): ?>Spent <?= e(money_plain($t["spent"])) ?><br><?php endif; ?>
                <?php if ((float) $t["earned"] > 0): ?>Earned <?= e(money_plain($t["earned"])) ?><?php endif; ?>
              </div>
            <?php endif; ?>
          </div>
        <?php endfor; ?>
      </div>
    </div>
    <div class="ww-cool-hint">Coloured chips are projected from your <a href="recurring.php">recurring transactions</a>. “Spent / Earned” is what actually happened that day. On a phone, swipe the calendar sideways.</div>
  </article>

  <section class="row g-3">
    <div class="col-xl-5"><article class="card-ww h-100">
      <div class="card-head"><h2>Next 30 days forecast</h2><span class="notif-icon good"><i class="bi bi-graph-up-arrow"></i></span></div>
      <div class="ww-cool-part"><div class="ww-cool-part-head"><span>Balance today</span><span><?= e(money_plain($forecast["balance"])) ?></span></div></div>
      <div class="ww-cool-part"><div class="ww-cool-part-head"><span>Recurring income coming</span><span>+ <?= e(money_plain($forecast["bills_in"])) ?></span></div></div>
      <div class="ww-cool-part"><div class="ww-cool-part-head"><span>Recurring bills going out</span><span>- <?= e(money_plain($forecast["bills_out"])) ?></span></div></div>
      <hr>
      <div class="stat-title">After bills, in 30 days</div>
      <div class="stat-value <?= $forecast["after_bills"] < 0 ? "neg" : "" ?>"><?= money($forecast["after_bills"]) ?></div>
      <div class="stat-title mt-3">After your usual spending too</div>
      <div class="stat-value sm <?= $forecast["after_usual"] < 0 ? "neg" : "pos" ?>"><?= money($forecast["after_usual"]) ?></div>
      <p class="ww-cool-hint mb-0">How it works: today's balance (opening balances + all income − all expenses),
        plus recurring income and minus recurring bills due in the next 30 days.
        “Usual spending” also subtracts your average daily spend from the last 30 days
        (<?= e(money_plain($forecast["daily_spend"])) ?>/day × 30), so it is the cautious number.</p>
    </article></div>

    <div class="col-xl-7"><article class="card-ww h-100">
      <div class="card-head"><h2>Upcoming bills &amp; income</h2><a class="pill-btn sm" href="recurring.php">Manage recurring</a></div>
      <?php if (!$forecast["upcoming"]): ?>
        <div class="empty-state py-4"><div class="empty-state-icon mb-2"><i class="bi bi-calendar2-week"></i></div>
          <div class="fw-semibold">Nothing recurring in the next 30 days.</div>
          <div>Add rent, salary or subscriptions on the <a href="recurring.php">Recurring</a> page and they will appear here.</div></div>
      <?php else: ?>
      <div class="table-responsive"><table class="table align-middle">
        <thead><tr><th>DATE</th><th>NAME</th><th>FREQUENCY</th><th class="text-end">AMOUNT</th></tr></thead>
        <tbody>
        <?php foreach ($forecast["upcoming"] as $u): ?>
          <tr>
            <td class="text-nowrap"><?= date("D d M", strtotime($u["date"])) ?><?= $u["date"] === date("Y-m-d") ? ' <span class="pill good">Today</span>' : "" ?></td>
            <td><span class="tx-title"><span class="tx-avatar"><i class="bi bi-<?= e(category_icon($u["category"])) ?>"></i></span><?= e($u["title"]) ?></span></td>
            <td><?= e(ucfirst($u["frequency"])) ?></td>
            <td class="amount-cell text-end <?= $u["type"] === "income" ? "pos" : "" ?>"><?= $u["type"] === "income" ? "+" : "-" ?> <?= e(money_plain($u["amount"])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <?php endif; ?>
    </article></div>
  </section>
</main>
<?php include __DIR__ . "/partials/_footer.php"; ?>
<?php include __DIR__ . "/partials/_scripts.php"; ?>
</body>
</html>
