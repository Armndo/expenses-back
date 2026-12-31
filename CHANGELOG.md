## 0.17.1 (2026-12-30)

### Perf

- **summary**: ask what every month bills in one query for the history

## 0.17.0 (2026-12-28)

### BREAKING CHANGE

- GET /debts is gone; the debts come in /data.

### Feat

- **debts**: keep a paid debt as it is
- **lent**: convert a plain expense into a loan
- **lent**: serve the web of what is owed
- **lent**: forgive what is owed and search it
- **lent**: lend money and collect what is owed
- **debts**: record the parts of others in an expense
- **debts**: keep the people of the debts in their own table

### Fix

- **lent**: keep a loan or a shared expense before its collections
- **lent**: keep what is owed consistent

## 0.16.0 (2026-12-27)

### BREAKING CHANGE

- the expenses key of GET /data is now sources.

### Feat

- **data**: rename expenses to sources and send the debts of the forms

## 0.15.0 (2026-12-14)

### Feat

- **debts**: drop the category of a debt and keep showing what is still owed
- **debts**: send the debts of the month, their payments and a debt type in the search
- **debts**: add the debts of what people paid for the user

## 0.14.0 (2026-11-16)

### Feat

- **expensecontroller**: cut a recurring expense from one of its charges

## 0.13.0 (2026-11-16)

### Feat

- **recurring**: add what the recurring expenses bill to the summary
- **recurring**: add recurring expenses as a rule that repeats every N months

## 0.12.0 (2026-11-16)

### Feat

- **search**: search the records of all the months
- **summary**: add last_month_owed and last_month_paid
- **period**: answer the billing month of a record and add GET /period

## 0.11.0 (2026-11-09)

### Feat

- **deps**: update to Laravel 13 and Passport 13

## 0.10.0 (2026-11-09)

### Feat

- **backup**: back up a database with composer run backup-db

### Fix

- **deps**: update the composer dependencies with security advisories

## 0.9.0 (2026-11-09)

### Feat

- **deploy**: deploy the current branch with -c
- **sources**: create, edit and disable sources and categories

## 0.8.0 (2026-10-14)

### Feat

- **history**: take the median of the spending pace and fall back on the gross spent
- **history**: project the budget at the recent spending pace

### Fix

- **history**: average the spending pace only over the months the budget was active in

## 0.7.0 (2026-10-13)

### Feat

- **history**: project the budget again after the current month
- **history**: do not project the budget after the current month
- **history**: add the month range to /data and project the history up to the last bill
- **deploy**: take the branch as the second argument
- **budget**: add the incomes that are not flagged to the monthly budget

## 0.6.0 (2026-10-11)

### Feat

- **history**: add GET /history with the month by month summary

## 0.5.0 (2026-10-11)

### Feat

- **settings**: carry the budget over between months and add a budget start
- **settings**: move the balance start to the database and add a monthly budget
- **scripts**: add copy-db to copy one database over another
- **deploy**: add a deploy script that asks for the environment

### Fix

- **settings**: count the budget from the balance start month
- **deploy**: let environment variables override .env

## 0.4.0 (2026-10-10)

### Feat

- **summary**: subtract the pending instalments from the balance
- **appcontroller**: add the previous balance of each source to GET /data
- **currency**: value sources in other currencies with an exchange rate
- **appcontroller**: add transfers and the cash and debt split to GET /data
- **transfercontroller**: create, update and delete transfers
- **transfers**: add the transfers table and tell cards from accounts
- **factories**: add factories for sources, categories, expenses and incomes
- **appcontroller**: add the running balance to GET /data as summary
- **appcontroller**: order the incomes of a month by id descending
- **incomecontroller**: create, update and delete incomes
- **appcontroller**: bill incomes by the source cutoff period
- **usercontroller**: per-device token lifetime and logout revoking only current token
- reworked query using claude :)
- added next field for Expense model, change queries to include it (next period expenses)

### Fix

- **summary**: round instalment shares on whole cents, halves away from zero
- **summary**: round each instalment share to cents like the bank bills it
- **appcontroller**: make the balance previous + income - spent of the same month
- **appcontroller**: order incomes like expenses, by date and id descending
- **expensecontroller**: require target source to belong to the user when moving an expense
- **usercontroller**: fall back to web when device is not a string
- **appcontroller**: corrected the type in queries to HasMany

### Refactor

- **appcontroller**: share the expense period filter

## 0.3.0 (2025-11-17)

### BREAKING CHANGE

- must rename the endpoint used in the client from GET /expenses to GET /

### Feat

- **appcontroller**: added sum of expenses to categories object
- **category**: added color to model and created new migration for field
- **appcontroller**: added same query to get expenses_count on the cutoff date too for categories
- **appcontroller**: added count of expenses each month to categories
- session token lifetime extended from 1 hour to 1 day :)
- created AppController to move index functionality from ExpenseController
- **category**: added alias and order field to categories table, added sort by
- **expensescontroller**: added categories for index, store and update
- added categories model and foreign key to expenses model
- **cors**: added multiple FRONTEND_ORIGIN

### Fix

- changed empty endpoint to data to avoid CORS error
- **expensecontroller**: corrected offset of cutoff date for expenses
- **expensecontroller**: corrected not being able to change source of expense

## 0.2.0 (2025-03-19)

### Feat

- **expensecontroller**: coalescing cutoff date in query
- **expensecontroller**: implemented cutoff date in query
- implementing incomes
- **expensecontroller**: implemented correct ordering of expenses
- **expensecontroller**: implemented date from request for fetching expenses
- implemented CORS for local and live env, removed prefix for api routes
- **expensecontroller**: implemented instalment intervals
- **expensecontroller**: implemented instalment expenses in index, store and update functions
- implemented conventional commits with husky

### Fix

- **expensecontroller**: corrected query to match source's cutoff date
- **expensecontroller**: corrected query for instalment expenses, now working as expected
- added dateFormat in models in order to fix timestamp timezone insertion in database

## 0.1.0 (2025-02-24)

### Feat

- implemented commitizen init for bumping
- **config**: added local database connection
- **expensecontroller**: added count of expenses to sources, changed destroy function
- added logout endpoint and function, added ordering of expenses
- removed softdeletes (they were useless) on both models and migrations
- **usercontroller**: disabled revoke tokens
- **expense**: foce casting amount to float
- **expensecontroller**: implemented store, update and destroy expenses functions and endpoints
- **expensecontroller**: implemented date range for index internally
- implemented querying for regular expenses by current month
- created sources controller with basic authenticated index route
- created models for sources, expenses and incomes and added their relationships
- created migrations for sources, expenses and incomes
- implemented expiration of tokens, removed web routes
- implemented passport for authentication, changed user migration and model, added UserController
- installed api routes

### Fix

- changed token timeout to 1 hour
