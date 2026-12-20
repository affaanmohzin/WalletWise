<?php
require_once __DIR__ . "/partials/_app.php";
require_once __DIR__ . "/partials/_cool.php";
ww_cool_setup($conn);

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    csrf_check();
    $action = $_POST["action"] ?? "";
    if ($action === "add") {
        $direction = ($_POST["direction"] ?? "") === "i_owe" ? "i_owe" : "owed_to_me";
        $person = trim((string) ($_POST["person"] ?? ""));
        $amount = filter_var($_POST["amount"] ?? "", FILTER_VALIDATE_FLOAT);
        $due = trim((string) ($_POST["due_date"] ?? ""));
        $note = trim((string) ($_POST["note"] ?? ""));
        $pd = $due === "" ? null : DateTime::createFromFormat("!Y-m-d", $due);
        if ($person === "" || mb_strlen($person, "UTF-8") > 80) {
            flash_set("error", "Enter a name of 80 characters or fewer.");
        } elseif ($amount === false || $amount < 0.01 || $amount > 99999999.99) {
            flash_set("error", "Enter a valid amount greater than zero.");
        } elseif ($due !== "" && (!$pd || $pd->format("Y-m-d") !== $due)) {
            flash_set("error", "Choose a valid due date, or leave it empty.");
        } elseif (mb_strlen($note, "UTF-8") > 255) {
            flash_set("error", "Keep the note to 255 characters or fewer.");
        } else {
            db_exec($conn, "INSERT INTO udhaar (user_id, direction, person, amount, due_date, note) VALUES (?,?,?,?,?,?)",
                "issdss", [$userId, $direction, $person, round((float) $amount, 2), $due === "" ? null : $due, $note === "" ? null : $note]);
            flash_set("success", "Udhaar added for " . $person . ".");
        }
    } elseif ($action === "pay") {
        $id = (int) ($_POST["id"] ?? 0);
        $amount = filter_var($_POST["amount"] ?? "", FILTER_VALIDATE_FLOAT);
        $row = db_row($conn,
            "SELECT u.amount, COALESCE((SELECT SUM(p.amount) FROM udhaar_payments p WHERE p.udhaar_id=u.sno AND p.user_id=u.user_id),0) AS paid
             FROM udhaar u WHERE u.sno=? AND u.user_id=?", "ii", [$id, $userId]);
        if (!$row) {
            flash_set("error", "Udhaar not found.");
        } elseif ($amount === false || $amount < 0.01 || $amount > 99999999.99) {
            flash_set("error", "Enter a valid payment amount.");
        } elseif (round((float) $amount, 2) > round((float) $row["amount"] - (float) $row["paid"], 2) + 0.001) {
            flash_set("error", "That is more than the remaining balance of " . money_plain($row["amount"] - $row["paid"]) . ".");
        } else {
            db_exec($conn, "INSERT INTO udhaar_payments (udhaar_id, user_id, amount, paid_on) VALUES (?,?,?,?)",
                "iids", [$id, $userId, round((float) $amount, 2), date("Y-m-d")]);
            flash_set("success", "Payment recorded.");
        }
    } elseif ($action === "delete") {
        $id = (int) ($_POST["id"] ?? 0);
        $owned = db_value($conn, "SELECT sno FROM udhaar WHERE sno=? AND user_id=?", "ii", [$id, $userId]);
        if (!$owned) {
            flash_set("error", "Udhaar not found.");
        } else {
            db_exec($conn, "DELETE FROM udhaar_payments WHERE udhaar_id=? AND user_id=?", "ii", [$id, $userId]);
            db_exec($conn, "DELETE FROM udhaar WHERE sno=? AND user_id=?", "ii", [$id, $userId]);
            flash_set("success", "Udhaar deleted.");
        }
    }
    redirect("udhaar.php");
}

$rows = db_rows($conn,
    "SELECT u.*, COALESCE((SELECT SUM(p.amount) FROM udhaar_payments p WHERE p.udhaar_id=u.sno AND p.user_id=u.user_id),0) AS paid
     FROM udhaar u WHERE u.user_id=?
     ORDER BY (u.amount - COALESCE((SELECT SUM(p.amount) FROM udhaar_payments p WHERE p.udhaar_id=u.sno AND p.user_id=u.user_id),0)) <= 0,
              u.due_date IS NULL, u.due_date, u.sno DESC",
    "i", [$userId]);
$owedToMe = 0.0; $iOwe = 0.0;
foreach ($rows as $r) {
    $remaining = max(0, (float) $r["amount"] - (float) $r["paid"]);
    if ($r["direction"] === "i_owe") { $iOwe += $remaining; } else { $owedToMe += $remaining; }
}

$heading = "Udhaar"; $subheading = "Who owes you, and who you owe — no more forgetting.";
$pageTitle = "Udhaar";
include __DIR__ . "/partials/_head.php"; ?>
<body>
<?php include __DIR__ . "/partials/_nav.php"; ?>
<main class="app-main">
  <?php include __DIR__ . "/partials/_topbar.php"; ?>
  <?= ww_cool_css() ?>
  <?= ww_cool_toolbar("udhaar") ?>

  <section class="row g-3 mb-3">
    <div class="col-md-4"><article class="stat-card slim"><span class="stat-title">Owed to me</span><div class="stat-value sm pos"><?= money($owedToMe) ?></div></article></div>
    <div class="col-md-4"><article class="stat-card slim"><span class="stat-title">I owe</span><div class="stat-value sm <?= $iOwe > 0 ? "neg" : "" ?>"><?= money($iOwe) ?></div></article></div>
    <div class="col-md-4"><article class="stat-card slim"><span class="stat-title">Net</span><div class="stat-value sm <?= $owedToMe - $iOwe >= 0 ? "pos" : "neg" ?>"><?= money($owedToMe - $iOwe) ?></div></article></div>
  </section>

  <section class="row g-3">
    <div class="col-xl-4"><article class="card-ww">
      <div class="card-head"><h2>Add udhaar</h2></div>
      <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="add">
        <div class="mb-3"><label class="form-label" for="u-direction">Direction</label>
          <select class="form-select" id="u-direction" name="direction">
            <option value="owed_to_me">They owe me</option>
            <option value="i_owe">I owe them</option>
          </select></div>
        <div class="mb-3"><label class="form-label" for="u-person">Person</label>
          <input class="form-control" id="u-person" name="person" maxlength="80" placeholder="e.g. Ahmed" required></div>
        <div class="mb-3"><label class="form-label" for="u-amount">Amount</label>
          <div class="input-group"><span class="input-group-text">PKR</span>
          <input class="form-control" id="u-amount" name="amount" type="number" min="0.01" max="99999999.99" step="0.01" required></div></div>
        <div class="mb-3"><label class="form-label" for="u-due">Due date <span class="text-secondary">(optional)</span></label>
          <input class="form-control" id="u-due" name="due_date" type="date"></div>
        <div class="mb-3"><label class="form-label" for="u-note">Note <span class="text-secondary">(optional)</span></label>
          <input class="form-control" id="u-note" name="note" maxlength="255" placeholder="e.g. For the bike repair"></div>
        <button class="btn btn-success w-100" type="submit" style="min-height:46px"><i class="bi bi-plus-lg me-1"></i>Add udhaar</button>
      </form>
    </article></div>

    <div class="col-xl-8"><article class="card-ww ww-cool-fill-card">
      <div class="card-head"><h2>All udhaar</h2><span class="text-secondary small"><?= count($rows) ?> record<?= count($rows) === 1 ? "" : "s" ?></span></div>
      <?php if (!$rows): ?>
        <div class="empty-state py-4"><div class="empty-state-icon mb-2"><i class="bi bi-people"></i></div>
          <div class="fw-semibold">No udhaar yet.</div><div>Lent money to a friend? Add it here so you never forget.</div></div>
      <?php else: ?>
      <div class="table-responsive"><table class="table align-middle">
        <thead><tr><th>PERSON</th><th>REMAINING</th><th>DUE</th><th>PROGRESS</th><th class="text-end">ACTIONS</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r):
            $remaining = max(0, (float) $r["amount"] - (float) $r["paid"]);
            $settled = $remaining <= 0.005;
            $overdue = !$settled && $r["due_date"] && $r["due_date"] < date("Y-m-d");
            $pct = $r["amount"] > 0 ? min(100, round((float) $r["paid"] / (float) $r["amount"] * 100)) : 100;
            $reminder = $r["direction"] === "i_owe"
                ? "Assalam-o-Alaikum " . $r["person"] . ", I owe you " . money_plain($remaining) . ". I will return it soon, InshaAllah."
                : "Assalam-o-Alaikum " . $r["person"] . ", a gentle reminder about the " . money_plain($remaining) . " udhaar"
                    . ($r["due_date"] ? " (due " . date("d M Y", strtotime($r["due_date"])) . ")" : "") . ". Please return it when you can. JazakAllah!";
        ?>
          <tr class="<?= $settled ? "ww-cool-settled" : "" ?>">
            <td><span class="tx-title"><span class="tx-avatar"><i class="bi bi-<?= $r["direction"] === "i_owe" ? "arrow-up-right" : "arrow-down-left" ?>"></i></span>
              <span><?= e($r["person"]) ?><br><small class="text-secondary"><?= $r["direction"] === "i_owe" ? "I owe them" : "Owes me" ?><?= $r["note"] ? " · " . e($r["note"]) : "" ?></small></span></span></td>
            <td class="amount-cell <?= $r["direction"] === "i_owe" ? "" : "pos" ?>"><?= e(money_plain($remaining)) ?>
              <br><small class="text-secondary">of <?= e(money_plain($r["amount"])) ?></small></td>
            <td class="text-nowrap"><?php if ($settled): ?><span class="pill good"><i class="bi bi-check-circle"></i> Settled</span>
              <?php elseif ($r["due_date"]): ?><span class="<?= $overdue ? "ww-cool-overdue" : "" ?>"><?= date("d M Y", strtotime($r["due_date"])) ?><?= $overdue ? " · overdue" : "" ?></span>
              <?php else: ?>—<?php endif; ?></td>
            <td style="min-width:110px"><div class="goal-track"><div class="goal-fill" style="width:<?= max($pct, 4) ?>%"><?= $pct ?>%</div></div></td>
            <td class="text-end">
              <?php if (!$settled): ?>
              <form class="d-flex gap-1 justify-content-end mb-1" method="post">
                <?= csrf_field() ?><input type="hidden" name="action" value="pay"><input type="hidden" name="id" value="<?= (int) $r["sno"] ?>">
                <input class="form-control form-control-sm" style="width:110px;min-height:40px" type="number" name="amount" min="0.01" step="0.01"
                  max="<?= e(number_format($remaining, 2, ".", "")) ?>" placeholder="Paid" aria-label="Payment amount for <?= e($r["person"]) ?>" required>
                <button class="btn btn-success btn-sm" style="min-height:40px" type="submit">Record</button>
              </form>
              <button class="pill-btn sm ww-cool-copy" type="button" data-msg="<?= e($reminder) ?>"><i class="bi bi-clipboard me-1"></i>Copy reminder</button>
              <?php endif; ?>
              <form class="d-inline" method="post" onsubmit="return confirm('Delete this udhaar and its payments?');">
                <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $r["sno"] ?>">
                <button class="expense-action delete" type="submit" aria-label="Delete udhaar for <?= e($r["person"]) ?>"><i class="bi bi-trash"></i></button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <?php endif; ?>
    </article></div>
  </section>
</main>
<?php include __DIR__ . "/partials/_footer.php"; ?>
<?php include __DIR__ . "/partials/_scripts.php"; ?>
<script>
document.querySelectorAll(".ww-cool-copy").forEach(function (btn) {
  btn.addEventListener("click", function () {
    var msg = btn.getAttribute("data-msg") || "";
    function done() {
      var old = btn.innerHTML;
      btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Copied!';
      setTimeout(function () { btn.innerHTML = old; }, 1800);
    }
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(msg).then(done).catch(function () { fallback(); });
    } else { fallback(); }
    function fallback() {
      var ta = document.createElement("textarea");
      ta.value = msg; ta.style.position = "fixed"; ta.style.opacity = "0";
      document.body.appendChild(ta); ta.select();
      try { document.execCommand("copy"); done(); } catch (e) { window.prompt("Copy this reminder:", msg); }
      document.body.removeChild(ta);
    }
  });
});
</script>
</body>
</html>
