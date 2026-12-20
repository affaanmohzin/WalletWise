WalletWise — Cool Pack
======================

WHAT'S NEW
----------
1. Money Health Score (0-100) + tracking streak + badges — on the dashboard
2. Magic Quick Add — type "500 chai", "Rs 1,500 petrol" or "salary 80000"
   on the dashboard and it creates the transaction for you
3. Udhaar tracker (udhaar.php) — who owes you / who you owe, partial
   payments, due dates, overdue warnings, copy-a-reminder button
4. Bill calendar (calendar.php) — recurring bills/salary on a month
   calendar + a 30-day cashflow forecast
5. Monthly Wrapped (wrapped.php) — your month in money on one card,
   with a Print / save PDF button
6. Receipt photos — click the receipt icon next to any transaction on
   the Transactions page to upload / replace / remove a receipt image
7. Dashboard layout fill — the Money flow graph and Budget donut keep
   their exact look, but the cards are now balanced with no empty space:
   a period summary strip sits under the flow chart, the budget legend
   shows each category's amount and %, and Recent transactions / Saving
   goals have summary footers. Everything is matched to your purple
   Outfit design (light and dark mode).

INSTALL (2 minutes)
-------------------
1. Back up first: copy your whole WalletWise folder somewhere safe
   (and export your database from phpMyAdmin if you can).
2. Unzip walletwise-cool-pack.zip OVER your WalletWise folder in htdocs
   (the folder that contains dashboard.php). Say yes to replacing
   dashboard.php and transactions.php.
   - This zip does NOT contain your partials/ folder, assets/, or any
     config/settings, so nothing of yours is overwritten except those
     two pages, which keep your exact design.
3. Open WalletWise in your browser and press Ctrl+F5 (hard refresh).
4. Open the Dashboard. The new "Cool pack" section appears at the top,
   with links to Udhaar, Bill calendar and Monthly Wrapped.
   The new database tables (udhaar, udhaar_payments) and the receipt
   column create themselves automatically on that first visit —
   there is nothing to import or run by hand.

NOTES
-----
- Receipt images are saved in uploads/receipts/ (created automatically).
  If an upload fails, make sure that folder is writable.
- Quick Add uses your first account and today's date. You can edit the
  transaction afterwards like any other.
- The 30-day forecast explains its formula on the calendar page.
- If anything looks wrong, send a screenshot of that page.
