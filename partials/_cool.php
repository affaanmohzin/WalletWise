<?php
/**
 * WalletWise "Cool Pack" shared library.
 *
 * Loaded after partials/_app.php by dashboard.php, udhaar.php, calendar.php,
 * wrapped.php and receipt.php. Everything here is additive: it creates its
 * own tables (udhaar, udhaar_payments) and one nullable column
 * (transactions.receipt_path) if they do not exist yet, and never touches
 * existing data. Safe to run on every page load (idempotent).
 */
if (defined("WW_COOL_LOADED")) { return; }
define("WW_COOL_LOADED", true);

/** Create cool-pack tables / column if missing. Runs automatically. */
function ww_cool_setup($conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    if (!($conn instanceof mysqli)) { return; } // real app always passes mysqli

    $conn->query(
        "CREATE TABLE IF NOT EXISTS udhaar (
            sno INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT UNSIGNED NOT NULL,
            direction VARCHAR(20) NOT NULL,
            person VARCHAR(80) NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            due_date DATE NULL,
            note VARCHAR(255) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (sno),
            KEY idx_udhaar_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    $conn->query(
        "CREATE TABLE IF NOT EXISTS udhaar_payments (
            sno INT UNSIGNED NOT NULL AUTO_INCREMENT,
            udhaar_id INT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            paid_on DATE NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (sno),
            KEY idx_udhaar_payments_udhaar (udhaar_id),
            KEY idx_udhaar_payments_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    // transactions.receipt_path, only if the column is missing.
    $colResult = $conn->query(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'transactions' AND COLUMN_NAME = 'receipt_path'"
    );
    $col = $colResult ? (int) $colResult->fetch_row()[0] : 1;
    if ((int) $col === 0) {
        $conn->query("ALTER TABLE transactions ADD COLUMN receipt_path VARCHAR(255) NULL");
    }
}

/* ------------------------------------------------------------------ */
/* Magic Quick Add parser                                              */
/* ------------------------------------------------------------------ */

/** Pick a real category key for a title, using keyword synonyms. */
function ww_cool_category_for(string $title, string $type): string
{
    $map = $type === "income" ? WW_INCOME_CATEGORIES : WW_EXPENSE_CATEGORIES;
    $keys = array_keys($map);
    $lower = mb_strtolower($title, "UTF-8");

    // 1) The title literally mentions a category (or a word from one).
    foreach ($keys as $key) {
        $k = mb_strtolower($key, "UTF-8");
        if ($k !== "" && mb_strpos($lower, $k) !== false) { return $key; }
    }
    foreach ($keys as $key) {
        foreach (preg_split('/[^a-z]+/', mb_strtolower($key, "UTF-8")) as $word) {
            if (strlen($word) >= 4 && preg_match('/\b' . preg_quote($word, '/') . '\b/', $lower)) {
                return $key;
            }
        }
    }

    // 2) Everyday words -> fragments to look for inside a category name.
    $synonyms = $type === "income" ? [
        "salary" => ["salary", "pay"], "wage" => ["salary", "pay"],
        "bonus" => ["bonus", "salary", "other"], "freelance" => ["freelance", "business", "other"],
        "business" => ["business", "other"], "profit" => ["business", "invest", "other"],
        "refund" => ["refund", "other"], "dividend" => ["invest", "other"],
        "interest" => ["invest", "other"], "pension" => ["pension", "other"],
        "commission" => ["business", "other"], "gift" => ["gift", "other"],
        "received" => ["other"], "income" => ["other"],
    ] : [
        "chai" => ["food", "dining", "eat"], "tea" => ["food", "dining"],
        "coffee" => ["food", "dining"], "food" => ["food", "dining"],
        "lunch" => ["food", "dining"], "dinner" => ["food", "dining"],
        "breakfast" => ["food", "dining"], "restaurant" => ["food", "dining"],
        "pizza" => ["food", "dining"], "burger" => ["food", "dining"],
        "snack" => ["food", "dining"], "groceries" => ["grocer", "food"],
        "grocery" => ["grocer", "food"], "milk" => ["grocer", "food"],
        "vegetable" => ["grocer", "food"], "fruit" => ["grocer", "food"],
        "petrol" => ["transport", "fuel", "vehicle"], "fuel" => ["transport", "fuel"],
        "diesel" => ["transport", "fuel"], "uber" => ["transport", "travel"],
        "careem" => ["transport", "travel"], "taxi" => ["transport", "travel"],
        "bus" => ["transport", "travel"], "rickshaw" => ["transport", "travel"],
        "flight" => ["travel", "transport"], "train" => ["travel", "transport"],
        "car" => ["transport", "vehicle"], "bike" => ["transport", "vehicle"],
        "rent" => ["rent", "housing", "home", "bill"], "electricity" => ["bill", "utilit"],
        "bill" => ["bill", "utilit"], "internet" => ["bill", "utilit"],
        "mobile" => ["bill", "utilit", "phone"], "phone" => ["bill", "utilit"],
        "water" => ["bill", "utilit"], "gas" => ["bill", "utilit", "transport"],
        "shopping" => ["shopping"], "clothes" => ["shopping", "cloth"],
        "shoes" => ["shopping", "cloth"], "dress" => ["shopping", "cloth"],
        "medicine" => ["health", "medical"], "doctor" => ["health", "medical"],
        "hospital" => ["health", "medical"], "pharmacy" => ["health", "medical"],
        "movie" => ["entertainment", "fun"], "netflix" => ["entertainment", "subscription"],
        "game" => ["entertainment", "fun"], "school" => ["education", "school"],
        "college" => ["education"], "course" => ["education"], "book" => ["education", "shopping"],
        "fee" => ["education", "bill"], "gym" => ["health", "fitness", "entertainment"],
        "subscription" => ["subscription", "entertainment", "bill"],
    ];
    foreach ($synonyms as $word => $fragments) {
        if (!preg_match('/\b' . preg_quote($word, '/') . '\b/', $lower)) { continue; }
        foreach ($fragments as $fragment) {
            foreach ($keys as $key) {
                if (mb_strpos(mb_strtolower($key, "UTF-8"), $fragment) !== false) { return $key; }
            }
        }
    }

    // 3) Fall back to an "Other"-style category, else the first one.
    foreach ($keys as $key) {
        if (mb_stripos($key, "other") !== false) { return $key; }
    }
    return $keys[0] ?? "Other";
}

/**
 * Parse "500 chai", "chai 500", "Rs 1,500 petrol", "5k rent",
 * "1.5k groceries", "salary 80000" into a transaction.
 * Returns ["type","title","amount","category"] or ["error" => message].
 */
function ww_cool_quick_parse(string $text): array
{
    $text = trim(preg_replace('/\s+/', ' ', $text));
    if ($text === "") {
        return ["error" => "Type something like “500 chai” or “salary 80000”."];
    }

    // Find amount candidates; prefer one with Rs/k, or at either end.
    if (!preg_match_all(
        '/(?:rs\.?|pkr)\s*(\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?)\s*(k|lakh|lac)?\b|(\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?)\s*(k|lakh|lac)\b|(\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?)\b/i',
        $text,
        $matches,
        PREG_OFFSET_CAPTURE
    )) {
        return ["error" => "I could not find an amount. Try “500 chai” or “salary 80000”."];
    }
    $best = null;
    foreach ($matches[0] as $i => $whole) {
        $raw = $matches[1][$i][0] !== "" ? $matches[1][$i][0]
            : ($matches[3][$i][0] !== "" ? $matches[3][$i][0] : $matches[5][$i][0]);
        $suffix = strtolower($matches[2][$i][0] !== "" ? $matches[2][$i][0] : $matches[4][$i][0]);
        $amount = (float) str_replace(",", "", $raw);
        if ($suffix === "k") { $amount *= 1000; }
        if ($suffix === "lakh" || $suffix === "lac") { $amount *= 100000; }
        $score = 0;
        if (preg_match('/rs|pkr/i', $whole[0]) || $suffix !== "") { $score += 2; }
        if ($whole[1] === 0 || $whole[1] + strlen($whole[0]) >= strlen($text)) { $score += 2; }
        if ($best === null || $score > $best["score"]) {
            $best = ["amount" => $amount, "offset" => $whole[1], "length" => strlen($whole[0]), "score" => $score];
        }
    }
    $amount = round($best["amount"], 2);
    if ($amount < 0.01 || $amount > 99999999.99) {
        return ["error" => "That amount does not look right. Try “500 chai”."];
    }

    // Title = the text with the amount (and currency words) removed.
    $title = trim(substr($text, 0, $best["offset"]) . " " . substr($text, $best["offset"] + $best["length"]));
    $title = trim(preg_replace('/\b(rs\.?|pkr)\b/i', '', $title));
    $title = trim(preg_replace('/\s+/', ' ', $title), " \t\n\r\0\x0B-–—,.:;");

    $lower = mb_strtolower($title, "UTF-8");
    $incomeWords = ["salary", "income", "received", "bonus", "freelance", "refund",
        "profit", "commission", "pension", "dividend", "wage", "got paid", "paid me"];
    $type = "expense";
    foreach ($incomeWords as $word) {
        if (preg_match('/\b' . preg_quote($word, '/') . '\b/', $lower)) { $type = "income"; break; }
    }

    $category = ww_cool_category_for($title, $type);
    if ($title === "") {
        $title = $type === "income" ? "Quick income" : $category;
    } else {
        $title = mb_strtoupper(mb_substr($title, 0, 1, "UTF-8"), "UTF-8") . mb_substr($title, 1, null, "UTF-8");
    }
    if (mb_strlen($title, "UTF-8") > 150) { $title = mb_substr($title, 0, 150, "UTF-8"); }

    return ["type" => $type, "title" => $title, "amount" => $amount, "category" => $category];
}

/* ------------------------------------------------------------------ */
/* Money Health Score                                                  */
/* ------------------------------------------------------------------ */

/**
 * Health score 0-100 for a month (default: current month), from four
 * 25-point parts. New / zero-income users get neutral part-scores with
 * an explanation instead of a scary zero.
 */
function ww_cool_health($conn, int $userId, ?string $monthStart = null): array
{
    $monthStart = $monthStart ?: date("Y-m-01");
    $monthEnd = date("Y-m-t", strtotime($monthStart));
    $isCurrent = $monthStart === date("Y-m-01");
    $prevStart = date("Y-m-01", strtotime($monthStart . " -1 month"));
    $prevEnd = date("Y-m-t", strtotime($prevStart));

    $income = sum_type($conn, $userId, "income", $monthStart, $monthEnd);
    $expense = sum_type($conn, $userId, "expense", $monthStart, $monthEnd);
    $parts = [];

    // 1) Savings rate (25)
    if ($income > 0) {
        $rate = ($income - $expense) / $income * 100;
        $score = $rate >= 30 ? 25 : ($rate >= 20 ? 21 : ($rate >= 10 ? 16 : ($rate >= 0 ? 10 : max(0, 10 + $rate / 2))));
        $note = number_format($rate, 1) . "% of income kept this month";
    } elseif ($expense > 0) {
        $rate = null; $score = 4;
        $note = "Spending recorded, but no income yet — add your income to lift this";
    } else {
        $rate = null; $score = 12;
        $note = "No income or spending yet this month";
    }
    $parts[] = ["label" => "Savings rate", "score" => (int) round($score), "max" => 25, "note" => $note];

    // 2) Budget adherence (25)
    $budgets = db_rows(
        $conn,
        "SELECT b.category, b.monthly_limit, COALESCE((SELECT SUM(t.amount) FROM transactions t
            WHERE t.user_id=b.user_id AND t.type='expense' AND t.category=b.category
            AND t.expense_date BETWEEN ? AND ?),0) AS spent
         FROM budgets b WHERE b.user_id=?",
        "ssi",
        [$monthStart, $monthEnd, $userId]
    );
    if ($budgets) {
        $within = 0;
        foreach ($budgets as $b) { if ((float) $b["spent"] <= (float) $b["monthly_limit"]) { $within++; } }
        $score = 25 * $within / count($budgets);
        $note = $within . " of " . count($budgets) . " category budgets within limit";
    } else {
        $score = 12;
        $note = "No budgets set yet — set one on the Budget page";
    }
    $parts[] = ["label" => "Budget control", "score" => (int) round($score), "max" => 25, "note" => $note];

    // 3) Spending trend vs last month (25). For the current month compare
    //    month-to-date with the same number of days last month.
    if ($isCurrent) {
        $day = (int) date("j");
        $prevSameEnd = date("Y-m-d", strtotime($prevStart . " +" . ($day - 1) . " days"));
        if ($prevSameEnd > $prevEnd) { $prevSameEnd = $prevEnd; }
        $prevExpense = sum_type($conn, $userId, "expense", $prevStart, $prevSameEnd);
    } else {
        $prevExpense = sum_type($conn, $userId, "expense", $prevStart, $prevEnd);
    }
    if ($prevExpense > 0) {
        $change = ($expense - $prevExpense) / $prevExpense * 100;
        $score = $change <= -10 ? 25 : ($change <= 0 ? 21 : ($change <= 10 ? 16 : ($change <= 30 ? 10 : 5)));
        $note = ($change >= 0 ? "+" : "") . number_format($change, 1) . "% spending vs last month";
    } else {
        $score = 15;
        $note = "No spending last month to compare with yet";
    }
    $parts[] = ["label" => "Spending trend", "score" => (int) round($score), "max" => 25, "note" => $note];

    // 4) Goal progress (25)
    $goals = db_rows(
        $conn,
        "SELECT g.target_amount, COALESCE(SUM(d.amount),0) AS saved FROM goals g
         LEFT JOIN goal_deposits d ON d.goal_id=g.sno AND d.user_id=g.user_id
         WHERE g.user_id=? GROUP BY g.sno, g.target_amount",
        "i",
        [$userId]
    );
    if ($goals) {
        $progress = 0.0; $reached = 0;
        foreach ($goals as $g) {
            $p = $g["target_amount"] > 0 ? min(1, (float) $g["saved"] / (float) $g["target_amount"]) : 0;
            $progress += $p;
            if ($p >= 1) { $reached++; }
        }
        $avg = $progress / count($goals);
        $score = 5 + 20 * $avg;
        $note = round($avg * 100) . "% average goal progress" . ($reached ? " · " . $reached . " reached" : "");
    } else {
        $score = 12;
        $note = "No saving goals yet — create one on the Goals page";
    }
    $parts[] = ["label" => "Goal progress", "score" => (int) round($score), "max" => 25, "note" => $note];

    $total = 0;
    foreach ($parts as $p) { $total += $p["score"]; }
    $total = max(0, min(100, $total));
    $label = $total >= 80 ? "Excellent" : ($total >= 65 ? "Healthy" : ($total >= 50 ? "Getting there" : ($total >= 35 ? "Needs care" : "Just starting")));

    return [
        "score" => $total, "label" => $label, "parts" => $parts,
        "income" => $income, "expense" => $expense, "savings_rate" => $rate,
        "month_start" => $monthStart, "month_end" => $monthEnd,
    ];
}

/* ------------------------------------------------------------------ */
/* Streaks & badges                                                    */
/* ------------------------------------------------------------------ */

function ww_cool_streak_badges($conn, int $userId): array
{
    $days = db_rows(
        $conn,
        "SELECT DISTINCT expense_date FROM transactions WHERE user_id=? AND expense_date<=?
         ORDER BY expense_date DESC LIMIT 400",
        "is",
        [$userId, date("Y-m-d")]
    );
    $dates = array_map(fn($r) => $r["expense_date"], $days);

    // Current streak: alive if the latest day is today or yesterday.
    $streak = 0;
    if ($dates && ($dates[0] === date("Y-m-d") || $dates[0] === date("Y-m-d", strtotime("-1 day")))) {
        $expect = $dates[0];
        foreach ($dates as $d) {
            if ($d !== $expect) { break; }
            $streak++;
            $expect = date("Y-m-d", strtotime($expect . " -1 day"));
        }
    }
    // Longest streak ever (within the fetched window).
    $longest = 0; $run = 0; $prev = null;
    foreach (array_reverse($dates) as $d) {
        $run = ($prev !== null && date("Y-m-d", strtotime($prev . " +1 day")) === $d) ? $run + 1 : 1;
        $longest = max($longest, $run);
        $prev = $d;
    }

    $txnCount = (int) db_value($conn, "SELECT COUNT(*) FROM transactions WHERE user_id=?", "i", [$userId]);
    $goalReached = (int) db_value(
        $conn,
        "SELECT COUNT(*) FROM goals g WHERE g.user_id=? AND g.target_amount>0
         AND (SELECT COALESCE(SUM(amount),0) FROM goal_deposits d WHERE d.goal_id=g.sno AND d.user_id=g.user_id) >= g.target_amount",
        "i",
        [$userId]
    ) > 0;
    $monthStart = date("Y-m-01"); $monthEnd = date("Y-m-t");
    $budgetRows = db_rows(
        $conn,
        "SELECT b.monthly_limit, COALESCE((SELECT SUM(t.amount) FROM transactions t
            WHERE t.user_id=b.user_id AND t.type='expense' AND t.category=b.category
            AND t.expense_date BETWEEN ? AND ?),0) AS spent FROM budgets b WHERE b.user_id=?",
        "ssi",
        [$monthStart, $monthEnd, $userId]
    );
    $budgetOk = (bool) $budgetRows;
    foreach ($budgetRows as $b) { if ((float) $b["spent"] > (float) $b["monthly_limit"]) { $budgetOk = false; } }
    $income = sum_type($conn, $userId, "income", $monthStart, $monthEnd);
    $expense = sum_type($conn, $userId, "expense", $monthStart, $monthEnd);
    $superSaver = $income > 0 && ($income - $expense) / $income >= 0.20;

    $badges = [
        ["icon" => "flag", "label" => "First step", "earned" => $txnCount >= 1, "hint" => "Add your first transaction"],
        ["icon" => "fire", "label" => "7-day streak", "earned" => $longest >= 7, "hint" => "Track 7 days in a row"],
        ["icon" => "lightning-charge", "label" => "30-day streak", "earned" => $longest >= 30, "hint" => "Track 30 days in a row"],
        ["icon" => "trophy", "label" => "Goal getter", "earned" => $goalReached, "hint" => "Reach a saving goal"],
        ["icon" => "shield-check", "label" => "Budget boss", "earned" => $budgetOk, "hint" => "Stay within every budget this month"],
        ["icon" => "piggy-bank", "label" => "Super saver", "earned" => $superSaver, "hint" => "Keep 20%+ of this month's income"],
    ];

    return ["streak" => $streak, "longest" => $longest, "badges" => $badges];
}

/* ------------------------------------------------------------------ */
/* Recurring occurrences & 30-day forecast                             */
/* ------------------------------------------------------------------ */

/** Expand recurring rows into dated occurrences between $from and $to. */
function ww_cool_occurrences(array $rows, string $from, string $to): array
{
    $out = [];
    foreach ($rows as $r) {
        if (empty($r["active"])) { continue; }
        $freq = $r["frequency"] ?? "monthly";
        $anchorDay = (int) date("j", strtotime($r["next_due"]));
        $date = $r["next_due"];
        $guard = 0;
        while ($date <= $to && $guard++ < 500) {
            if ($date >= $from) {
                $out[] = [
                    "date" => $date, "title" => $r["title"], "amount" => (float) $r["amount"],
                    "type" => $r["type"], "category" => $r["category"], "frequency" => $freq,
                ];
            }
            if ($freq === "daily") {
                $date = date("Y-m-d", strtotime($date . " +1 day"));
            } elseif ($freq === "weekly") {
                $date = date("Y-m-d", strtotime($date . " +7 days"));
            } else {
                // Monthly, keeping the original day-of-month where possible.
                $next = strtotime(date("Y-m-01", strtotime($date)) . " +1 month");
                $day = min($anchorDay, (int) date("t", $next));
                $date = date("Y-m-", $next) . str_pad((string) $day, 2, "0", STR_PAD_LEFT);
            }
        }
    }
    usort($out, fn($a, $b) => strcmp($a["date"], $b["date"]));
    return $out;
}

function ww_cool_forecast($conn, int $userId): array
{
    $today = date("Y-m-d");
    $until = date("Y-m-d", strtotime($today . " +29 days"));
    $opening = (float) db_value($conn, "SELECT COALESCE(SUM(opening_balance),0) FROM accounts WHERE user_id=?", "i", [$userId]);
    $balance = $opening
        + sum_type($conn, $userId, "income", "1970-01-01", "2999-12-31")
        - sum_type($conn, $userId, "expense", "1970-01-01", "2999-12-31");

    $recurring = db_rows(
        $conn,
        "SELECT title, amount, type, category, frequency, next_due, active
         FROM recurring_transactions WHERE user_id=? AND active=1",
        "i",
        [$userId]
    );
    $upcoming = ww_cool_occurrences($recurring, $today, $until);
    $billsOut = 0.0; $billsIn = 0.0;
    foreach ($upcoming as $u) {
        if ($u["type"] === "income") { $billsIn += $u["amount"]; } else { $billsOut += $u["amount"]; }
    }
    $afterBills = $balance + $billsIn - $billsOut;

    $last30Start = date("Y-m-d", strtotime($today . " -29 days"));
    $recentSpend = sum_type($conn, $userId, "expense", $last30Start, $today);
    $dailySpend = $recentSpend / 30;
    $afterUsual = $afterBills - $dailySpend * 30;

    return [
        "balance" => $balance, "upcoming" => $upcoming,
        "bills_in" => $billsIn, "bills_out" => $billsOut, "after_bills" => $afterBills,
        "daily_spend" => $dailySpend, "after_usual" => $afterUsual,
        "from" => $today, "until" => $until,
    ];
}

/* ------------------------------------------------------------------ */
/* Shared UI bits                                                      */
/* ------------------------------------------------------------------ */

function ww_cool_css(): string
{
    return '<style>
/* Cool pack, styled with WalletWise design design variables (style.css) so it
   matches the purple Outfit theme in light and dark mode. */
.ww-cool-links{display:flex;flex-wrap:wrap;gap:.5rem}
.ww-cool-links a{display:inline-flex;align-items:center;gap:.45rem;min-height:3rem;padding:.5rem 1.1rem;border:1px solid var(--line);border-radius:999px;background:var(--card);color:var(--ink);text-decoration:none;font-size:.92rem;font-weight:500;transition:all .15s}
.ww-cool-links a:hover{border-color:var(--primary);color:var(--primary);background:var(--primary-soft)}
.ww-cool-links a.ww-cool-active{background:var(--primary);border-color:var(--primary);color:#fff;box-shadow:0 .5rem 1.2rem rgba(124,106,247,.3)}
.ww-cool-section{height:auto}
.ww-cool-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:1.4rem}
.ww-cool-ring-wrap{display:flex;align-items:center;gap:1.1rem;flex-wrap:wrap}
.ww-cool-ring{position:relative;width:118px;height:118px;flex:0 0 auto}
.ww-cool-ring svg{width:118px;height:118px;transform:rotate(-90deg)}
.ww-cool-ring-num{position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;color:var(--ink)}
.ww-cool-ring-num strong{font-size:30px;line-height:1;font-weight:600}
.ww-cool-ring-num span{font-size:12px;color:var(--muted)}
.ww-cool-part{margin:.6rem 0;font-size:.88rem}
.ww-cool-part-head{display:flex;justify-content:space-between;gap:.5rem;font-weight:500;color:var(--ink)}
.ww-cool-part-note{color:var(--muted);font-size:.82rem}
.ww-cool-meter{height:.55rem;border-radius:99px;background:var(--primary-soft);overflow:hidden;margin-top:.3rem}
.ww-cool-meter>div{height:100%;border-radius:99px;background:linear-gradient(90deg,var(--primary-mid),var(--primary))}
.ww-cool-badges{display:flex;flex-wrap:wrap;gap:.5rem}
.ww-cool-badge{display:inline-flex;align-items:center;gap:.4rem;min-height:2.6rem;padding:.45rem .9rem;border:1px solid var(--line);border-radius:999px;background:var(--card);color:var(--ink-2);font-size:.86rem;font-weight:500}
.ww-cool-badge.earned{background:var(--primary-soft);border-color:var(--primary-mid);color:var(--primary)}
.ww-cool-badge.locked{opacity:.55;color:var(--muted)}
.ww-cool-quick{display:flex;gap:.5rem;flex-wrap:wrap}
.ww-cool-quick input{flex:1 1 220px;font-size:16px}
.ww-cool-quick button{min-height:3.4rem;padding:0 1.4rem}
.ww-cool-hint{font-size:.83rem;color:var(--muted);margin-top:.45rem}
.ww-cool-cal-scroll{overflow-x:auto;padding-bottom:.25rem}
.ww-cool-cal{display:grid;grid-template-columns:repeat(7,minmax(104px,1fr));gap:.45rem;min-width:760px}
.ww-cool-cal-head{font-size:.82rem;font-weight:600;text-align:center;padding:.3rem 0;color:var(--muted)}
.ww-cool-day{border:1px solid var(--line);border-radius:1.1rem;background:var(--field);padding:.5rem;min-height:92px;font-size:.83rem;color:var(--ink-2)}
.ww-cool-day.blank{border-color:transparent;background:transparent}
.ww-cool-day.today{border-color:var(--primary);background:var(--primary-soft);box-shadow:inset 0 0 0 1px var(--primary)}
.ww-cool-day-num{font-weight:600;color:var(--ink);margin-bottom:.3rem}
.ww-cool-chip{display:block;border-radius:.7rem;padding:.18rem .45rem;margin-bottom:.3rem;font-size:.78rem;line-height:1.35;word-break:break-word}
.ww-cool-chip.out{background:var(--bad-soft);color:var(--bad)}
.ww-cool-chip.in{background:var(--good-soft);color:var(--good)}
.ww-cool-day-total{color:var(--muted);font-size:.78rem}
.ww-cool-overdue{color:var(--bad);font-weight:600}
.ww-cool-settled{opacity:.6}
.ww-cool-wrapped{border:1px solid var(--line);border-radius:2.3rem;padding:1.5rem 1.6rem;background:linear-gradient(150deg,var(--primary-soft),var(--card) 65%);color:var(--ink)}
.ww-cool-wrapped h2{font-size:1.7rem;font-weight:600;margin:.2rem 0 1rem;color:var(--ink)}
.ww-cool-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:.8rem}
.ww-cool-stat{border:1px solid var(--line);border-radius:1.3rem;background:var(--card);padding:.9rem 1rem}
.ww-cool-stat span{display:block;font-size:.82rem;color:var(--muted)}
.ww-cool-stat strong{font-size:1.12rem;font-weight:600;color:var(--ink);overflow-wrap:anywhere}
.ww-cool-stat small{color:var(--muted)}
.ww-cool-receipt-img{max-width:100%;max-height:520px;border-radius:1.3rem;border:1px solid var(--line)}
/* Dashboard: fill the Money flow / Budget row so no blank space is left.
   The existing bar chart and donut ring markup/styles are untouched;
   the chart area simply grows to the card height. */
.ww-cool-flow-card,.ww-cool-budget-card,.ww-cool-recent-card,.ww-cool-goals-card{display:flex;flex-direction:column}
.ww-cool-flow-card .chart{flex:1 1 auto;height:auto;min-height:11.5rem}
.ww-cool-flow-summary{margin-top:1rem;background:var(--primary-soft);border-radius:1.3rem;padding:.85rem 1.1rem 1rem}
.ww-cool-flow-summary-title{font-size:.76rem;font-weight:600;letter-spacing:.04em;text-transform:uppercase;color:var(--primary);margin-bottom:.55rem}
.ww-cool-flow-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(128px,1fr));gap:.8rem}
.ww-cool-flow-stat span{display:block;font-size:.8rem;color:var(--muted)}
.ww-cool-flow-stat strong{display:block;font-size:1rem;font-weight:600;color:var(--ink);white-space:nowrap}
.ww-cool-flow-stat small{color:var(--muted);font-size:.78rem}
.ww-cool-budget-card .budget-wrap{flex:1 1 auto;align-items:stretch}
.ww-cool-budget-card .budget-legend{flex:1 1 auto;justify-content:space-evenly;gap:.55rem;padding:.3rem 0}
.ww-cool-budget-card .budget-legend li{align-items:flex-start}
.ww-cool-budget-card .budget-legend .dot{margin-top:.35rem}
.ww-cool-legend-text{display:flex;flex-direction:column;max-width:none!important;line-height:1.3}
.ww-cool-legend-text>span{max-width:9rem}
.ww-cool-legend-meta{color:var(--muted);font-size:.74rem;white-space:nowrap}
.ww-cool-budget-card .donut-box{align-self:center}
.ww-cool-fill-card{display:flex;flex-direction:column}.ww-cool-fill-card .empty-state{margin:auto 0}
.ww-cool-card-foot{margin-top:auto;padding-top:.95rem;border-top:1px solid var(--line)}
.ww-cool-recent-foot{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:.6rem;font-size:.86rem;color:var(--muted)}
.ww-cool-recent-foot strong{color:var(--ink);font-weight:600}
.ww-cool-goals-summary{font-size:.86rem;color:var(--muted)}
.ww-cool-goals-summary .ww-cool-part-head{margin-bottom:.1rem}
.text-secondary{color:var(--muted)!important}
@media (max-width:991.98px){.ww-cool-flow-card .chart{min-height:14rem}}
@media (max-width:767.98px){.ww-cool-flow-card .chart-bars{left:2.7rem}.ww-cool-flow-card .grid-row{margin-left:2.7rem}.ww-cool-flow-card .grid-row span{left:-2.7rem}.ww-cool-flow-card .bar{width:.62rem;border-radius:.45rem}.ww-cool-flow-card .bar-pair{gap:.12rem}}
@media (max-width:575px){.ww-cool-quick input{font-size:16px}.stat-value{font-size:1.22rem}.stat-value.sm{font-size:1.15rem}.stat-title{font-size:1rem}.ww-cool-wrapped{padding:1.1rem;border-radius:1.6rem}.ww-cool-stat strong{font-size:1rem}.ww-cool-flow-stats{grid-template-columns:1fr 1fr}}
@media print{
  body *{visibility:hidden}
  #ww-wrapped-card,#ww-wrapped-card *{visibility:visible}
  #ww-wrapped-card{position:absolute;left:0;top:0;width:100%;-webkit-print-color-adjust:exact;print-color-adjust:exact}
  .ww-cool-no-print{display:none!important}
}
</style>';
}

function ww_cool_toolbar(string $active): string
{
    $links = [
        "dashboard" => ["dashboard.php", "speedometer2", "Dashboard"],
        "udhaar" => ["udhaar.php", "people", "Udhaar"],
        "calendar" => ["calendar.php", "calendar3", "Bill calendar"],
        "wrapped" => ["wrapped.php", "gift", "Monthly Wrapped"],
    ];
    $html = '<div class="toolbar ww-cool-no-print"><div class="ww-cool-links">';
    foreach ($links as $key => [$href, $icon, $label]) {
        $html .= '<a href="' . e($href) . '"' . ($key === $active ? ' class="ww-cool-active"' : '')
            . '><i class="bi bi-' . e($icon) . '"></i>' . e($label) . '</a>';
    }
    return $html . '</div></div>';
}

/** The dashboard "Cool pack" section: health score, streak, quick add, links. */
function ww_cool_dashboard_section($conn, int $userId): void
{
    $health = ww_cool_health($conn, $userId);
    $sb = ww_cool_streak_badges($conn, $userId);
    $r = 52; $c = 2 * M_PI * $r;
    $filled = $health["score"] / 100 * $c;
    $ringColor = $health["score"] >= 55 ? "var(--primary)" : ($health["score"] >= 35 ? "var(--warn)" : "var(--bad)");
    echo ww_cool_css();
    ?>
  <section class="card-ww ww-cool-section mb-3" aria-label="Cool pack">
    <div class="card-head"><h2><i class="bi bi-stars me-2"></i>Cool pack</h2>
      <div class="ww-cool-links">
        <a href="udhaar.php"><i class="bi bi-people"></i>Udhaar</a>
        <a href="calendar.php"><i class="bi bi-calendar3"></i>Bill calendar</a>
        <a href="wrapped.php"><i class="bi bi-gift"></i>Monthly Wrapped</a>
      </div>
    </div>
    <div class="ww-cool-grid">
      <div>
        <div class="ww-cool-ring-wrap">
          <div class="ww-cool-ring" role="img" aria-label="Money health score <?= (int) $health["score"] ?> out of 100">
            <svg viewBox="0 0 118 118" fill="none">
              <circle cx="59" cy="59" r="<?= $r ?>" style="stroke:var(--primary-soft)" stroke-width="11"/>
              <circle cx="59" cy="59" r="<?= $r ?>" style="stroke:<?= $ringColor ?>" stroke-width="11" stroke-linecap="round"
                stroke-dasharray="<?= round($filled, 2) ?> <?= round($c, 2) ?>"/>
            </svg>
            <div class="ww-cool-ring-num"><strong><?= (int) $health["score"] ?></strong><span>/ 100</span></div>
          </div>
          <div>
            <div class="fw-semibold" style="font-size:1.15rem;color:var(--ink)">Money health: <?= e($health["label"]) ?></div>
            <div class="ww-cool-hint">Savings rate, budgets, spending trend<br>and goal progress, 25 points each.</div>
            <div class="mt-2"><span class="pill good"><i class="bi bi-fire"></i> <?= (int) $sb["streak"] ?>-day tracking streak</span></div>
          </div>
        </div>
        <?php foreach ($health["parts"] as $p): ?>
        <div class="ww-cool-part">
          <div class="ww-cool-part-head"><span><?= e($p["label"]) ?></span><span><?= (int) $p["score"] ?>/<?= (int) $p["max"] ?></span></div>
          <div class="ww-cool-meter"><div style="width:<?= round($p["score"] / $p["max"] * 100) ?>%"></div></div>
          <div class="ww-cool-part-note"><?= e($p["note"]) ?></div>
        </div>
        <?php endforeach; ?>
      </div>
      <div>
        <h3 class="h6 fw-semibold">Magic Quick Add</h3>
        <form class="ww-cool-quick" method="post" action="dashboard.php">
          <?= csrf_field() ?><input type="hidden" name="action" value="quick_add">
          <input class="form-control" type="text" name="quick_text" maxlength="160" autocomplete="off"
            placeholder="500 chai · salary 80000" aria-label="Quick add transaction" required>
          <button class="btn btn-success" type="submit"><i class="bi bi-magic me-1"></i>Add</button>
        </form>
        <div class="ww-cool-hint">Just type the amount and what it was for. “5k rent” and “1.5k groceries” work too. It uses your first account, today.</div>
        <h3 class="h6 fw-semibold mt-4">Badges</h3>
        <div class="ww-cool-badges">
          <?php foreach ($sb["badges"] as $b): ?>
          <span class="ww-cool-badge <?= $b["earned"] ? "earned" : "locked" ?>" title="<?= e($b["hint"]) ?>">
            <i class="bi bi-<?= e($b["icon"]) ?>"></i><?= e($b["label"]) ?><?= $b["earned"] ? ' <i class="bi bi-check-circle-fill"></i>' : "" ?>
          </span>
          <?php endforeach; ?>
        </div>
        <div class="ww-cool-hint">Longest streak so far: <?= (int) $sb["longest"] ?> day<?= $sb["longest"] === 1 ? "" : "s" ?>. Add a transaction every day to keep the fire going.</div>
      </div>
    </div>
  </section>
    <?php
}
