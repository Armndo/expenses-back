<?php

namespace App\Services;

use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\Debt;
use App\Models\Expense;
use App\Models\Income;
use App\Models\Transfer;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Money math of a user, computed from the billing periods of each source.
 *
 * A source's position up to a month is `incomes - billed expenses - transfers out + transfers in`,
 * counted from `expenses.balance_start`. The balance is the sum of the positions, "cash" the sum of the
 * accounts (sources without cutoff) and "debt" what the cards (sources with a cutoff) owe. The balance
 * ("total_money") also subtracts the instalments still to be billed, so a purchase weighs whole from its
 * first period.
 *
 * Every source keeps its own currency; the totals are converted to pesos with the user's exchange rates
 * (the current rate, for all the history).
 */
class Summary
{
  /** @var array<string, array<int, float>|null> */
  private array $positions = [];

  /** @var array<string, array<int, float>> month start => spent by source, so each month is queried once */
  private array $spent = [];

  /** @var array<string, array<int, float>> month start => what the recurring expenses bill by source, so each month is queried once */
  private array $recurringBilled = [];

  /** @var array<string, array<int, float>> month start => what the expenses that pay debts bill by source, so each month is queried once */
  private array $debtPaid = [];

  /** @var array<string, array<int, float>> month start => budget incomes by source, so each month is queried once */
  private array $budgetIncomes = [];

  /** @var \Illuminate\Support\Collection<int, Debt>|null the user's debts, read once for all the months */
  private $debts = null;

  /** @var array<string, float>|null */
  private ?array $rates = null;

  /** @var array<int, string>|null */
  private ?array $currencies = null;

  private ?\Illuminate\Support\Collection $lentRecords = null;

  public function __construct(private User $user) {}

  /**
   * Billing period of the month starting at `$start`, as SQL expressions over `sources`: from the
   * source cutoff to the day before the next one (a source without cutoff falls back to the
   * calendar month).
   */
  public static function period(string $start): array {
    return self::periodOfMonth("'$start'::date");
  }

  /** `period()` with the month as SQL: a date literal, or a column when a query goes over several months. */
  private static function periodOfMonth(string $month): array {
    return [
      "date(date_trunc('month', $month)::date + coalesce(sources.cutoff, 0))",
      "date(date_trunc('month', $month)::date + interval '1 month') - 1 + coalesce(sources.cutoff, 0)",
    ];
  }

  /**
   * Restricts an expenses query (already joined with `sources`) to the expenses billed in the period
   * starting at `$start`: regular ones by their effective date, instalments while any of their N
   * periods overlaps it, and recurring ones in the periods where one of their charges falls. The
   * effective date is `date`, or `date + 1 month` when `next` is true.
   *
   * A recurring expense is one row (its rule and its first charge) that repeats every `recurs_every` months
   * until `ends_on`: the charge number k has the date `date + k * recurs_every months` and falls in the
   * period k * recurs_every months after the first one (the cutoff takes days off the date, so the clamping of
   * a 31st to a shorter month does not move it to another period), so a period has a charge when its distance in
   * months from the first period is a multiple of `recurs_every` and the charge is not after `ends_on`.
   */
  public static function billedIn($query, string $start) {
    return self::billedInMonth($query, "'$start'::date");
  }

  /** `billedIn()` with the month as SQL: a date literal, or a column when a query goes over several months. */
  private static function billedInMonth($query, string $month) {
    [$periodStart, $periodEnd] = self::periodOfMonth($month);
    $effective = "case expenses.next when true then date(expenses.date + interval '1 month') else expenses.date end";
    // Months from the period of the first charge to the one starting at `$start` (negative before it).
    $first = "(($effective) - coalesce(sources.cutoff, 0))";
    $distance = "((extract(year from $month) * 12 + extract(month from $month) - extract(year from $first) * 12 - extract(month from $first))::int)";

    return $query->where(function ($q) use ($periodStart, $periodEnd, $effective, $distance) {
      $q->where(function ($q) use ($periodStart, $periodEnd, $effective) {
        $q->whereRaw("$effective between $periodStart and $periodEnd")
        ->whereNull("expenses.instalments")
        ->whereNull("expenses.recurs_every");
      })->orWhere(function ($q) use ($periodStart, $periodEnd, $effective) {
        $q->whereRaw("date($effective + interval '1 month' * (expenses.instalments - 1)) >= $periodStart and $effective <= $periodEnd")
        ->whereNotNull("expenses.instalments");
      })->orWhere(function ($q) use ($distance) {
        $q->whereNotNull("expenses.recurs_every")
        ->whereRaw("$distance >= 0 and mod($distance, expenses.recurs_every::int) = 0")
        ->whereRaw("(expenses.ends_on is null or expenses.date + ($distance * interval '1 month') <= expenses.ends_on)");
      });
    });
  }

  /**
   * The billing month (`YYYY-MM`) a date falls in for a source with `$cutoff` (null behaves as 0, the calendar month):
   * a month runs from its first day plus the cutoff to the day before the next one, so it is the month of the date minus
   * the cutoff days. A date of the 15th with a cutoff of 15 still belongs to the month before.
   */
  public static function periodOf(?int $cutoff, mixed $date): string {
    return Carbon::parse($date)->startOfDay()->subDays($cutoff ?? 0)->format("Y-m");
  }

  /**
   * The first and the last billing months (`YYYY-MM`) of an expense, from the same rules as `billedIn()`: the effective date is
   * `date`, or a month after when `next` is true (a month added without overflowing, like `date + interval '1 month'`), the
   * first period is the one it falls in, and an instalment of N periods ends in the one that holds `effective + N - 1 months`.
   * `last` is null for an expense without instalments, and for a recurring one it is the period of its last charge when it has an
   * `$endsOn` (null while it goes on).
   */
  public static function expensePeriods(?int $cutoff, mixed $date, bool $next, ?int $instalments, ?int $recursEvery = null, ?string $endsOn = null): array {
    $effective = Carbon::parse($date)->startOfDay();

    if ($next) {
      $effective = $effective->addMonthNoOverflow();
    }

    $last = $instalments ? self::periodOf($cutoff, $effective->copy()->addMonthsNoOverflow($instalments - 1)) : null;

    if ($recursEvery && $endsOn) {
      $last = self::recurringLastPeriod($cutoff, $date, $next, $recursEvery, $endsOn);
    }

    return [self::periodOf($cutoff, $effective), $last];
  }

  /**
   * The billing month (`YYYY-MM`) of the last charge of a recurring expense that ends on `$endsOn`: the last
   * `date + k * recurs_every months` that is not after it, or null when there is none.
   */
  public static function recurringLastPeriod(?int $cutoff, mixed $date, bool $next, int $recursEvery, string $endsOn): ?string {
    $first = Carbon::parse($date)->startOfDay();
    $end = Carbon::parse($endsOn)->startOfDay();
    $months = ($end->year - $first->year) * 12 + $end->month - $first->month;

    if ($first->copy()->addMonthsNoOverflow($months)->gt($end)) {
      $months--;
    }

    if ($months < 0) {
      return null;
    }

    $charge = $first->copy()->addMonthsNoOverflow(intdiv($months, $recursEvery) * $recursEvery);

    return self::periodOf($cutoff, $next ? $charge->addMonthNoOverflow() : $charge);
  }

  /** First day of the billing month of the first charge of a recurring expense. */
  private static function recurringFirstPeriod(?int $cutoff, mixed $date, bool $next): Carbon {
    $effective = Carbon::parse($date)->startOfDay();

    return Carbon::parse(self::periodOf($cutoff, $next ? $effective->addMonthNoOverflow() : $effective) . "-01");
  }

  /**
   * The date of the charge of a recurring expense in the billing month starting at `$start`, or null when it has none there. The
   * same rule as `billedIn()`, in PHP, for the items of `/data` and the range.
   */
  public static function recurringCharge(Expense $expense, ?int $cutoff, string $start): ?string {
    $first = self::recurringFirstPeriod($cutoff, $expense->date, (bool) $expense->next);
    $month = Carbon::parse($start)->startOfMonth();
    $distance = ($month->year - $first->year) * 12 + $month->month - $first->month;

    if ($distance < 0 || $distance % $expense->recurs_every !== 0) {
      return null;
    }

    $charge = Carbon::parse($expense->date)->addMonthsNoOverflow($distance);

    return $expense->ends_on !== null && $charge->gt(Carbon::parse($expense->ends_on)) ? null : $charge->toDateString();
  }

  /**
   * The date of the share of an instalment that bills in the month starting at `$start`: the day of the purchase moved forward as many
   * months as that share is from the first one, like the charges of a recurring expense. Null when no share bills there.
   */
  public static function instalmentCharge(Expense $expense, ?int $cutoff, string $start): ?string {
    $first = self::recurringFirstPeriod($cutoff, $expense->date, (bool) $expense->next);
    $month = Carbon::parse($start)->startOfMonth();
    $distance = ($month->year - $first->year) * 12 + $month->month - $first->month;

    return $distance < 0 || $distance >= $expense->instalments
      ? null
      : Carbon::parse($expense->date)->addMonthsNoOverflow($distance)->toDateString();
  }

  /** The calendar month (`YYYY-MM`) a transfer counts in: the money moves that day, so the cutoff does not apply. */
  public static function transferPeriod(mixed $date): string {
    return Carbon::parse($date)->format("Y-m");
  }

  /**
   * What an instalment bills in a month: `$amount / $instalments` rounded to cents, halves away from zero.
   * It works on whole cents because dividing floats gives results like 1200.4649999 for an exact
   * 1200.465, and the SQL in `spentBySource()`, the web and the app must all round the same way.
   */
  public static function share(float $amount, int $instalments): float {
    $cents = (int) round($amount * 100);
    $share = round(abs($cents) / $instalments);

    return ($cents < 0 ? -$share : $share) / 100;
  }

  /**
   * First month counted by the running balance: the user's setting, or the config when they have none.
   */
  public function balanceStart(): Carbon {
    // The fallback covers a stale cached config (config:cache run before config/expenses.php existed),
    // where the key is missing and Carbon would silently parse null as "now".
    return Carbon::parse($this->user->setting?->balance_start ?? config("expenses.balance_start") ?? "2026-09-01")->startOfMonth();
  }

  /** Pesos the user wants to spend a month, or null when they set no budget. */
  public function budget(): ?float {
    return $this->user->setting?->monthly_budget;
  }

  /** First month the budget counts from: the user's setting, or the balance start when they have none. */
  public function budgetStart(): Carbon {
    $start = $this->user->setting?->budget_start;

    return $start ? Carbon::parse($start)->startOfMonth() : $this->balanceStart();
  }

  /**
   * What the budget leaves for the month starting at `$start`, as `[carry, left]`, or `null` without a budget
   * or before the budget start. A month's spent is net of its incomes that are not `skip_budget` (a refund
   * or a shared payment gives back what it cost; a salary or an opening balance is flagged and does not count).
   * The carry is the sum of `budget - net spent` of every month since the start up to the previous one
   * (negative is debt, positive is what was saved, and both pass to the next month), and
   * `left = budget + carry - net spent`. Also `null` while a currency has no rate, because `spent` is incomplete.
   */
  private function budgetLeft(string $start): ?array {
    $budget = $this->budget();
    $month = Carbon::parse($start);
    $budgetStart = $this->budgetStart();

    if ($budget === null || $month->lt($budgetStart) || $budgetStart->diffInMonths($month) > 120 || $this->missingRates()) {
      return null;
    }

    $carry = 0.0;

    for ($m = $budgetStart->copy(); $m->lt($month); $m->addMonth()) {
      $carry += $budget - $this->netSpent($m->format("Y-m-d"));
    }

    $carry = round($carry, 2);

    return [$carry, round($budget + $carry - $this->netSpent($start), 2)];
  }

  /** The spent of the period starting at `$start`, in pesos, minus the incomes that count for the budget. */
  private function netSpent(string $start): float {
    return $this->spent($start) - $this->toBase($this->budgetIncomeBySource($start));
  }

  /**
   * What was spent in the month, in pesos: what the expenses bill plus what was lent out, less what was collected of what others owe.
   * Money counts when it leaves and is given back when it returns, so a month that collects more than it spends is negative.
   */
  private function spent(string $start): float {
    return round($this->toBase($this->spentBySource($start))
      + $this->toBase($this->loansBySource($start, $start))
      - $this->toBase($this->collectedBySource($start, $start)), 2);
  }

  /** Loans that leave each source from the period starting at `$first` to the one starting at `$start`: by its cutoff, like expenses. */
  private function loansBySource(string $first, string $start): array {
    return Debt::query()
    ->join("sources", "sources.id", "debts.source_id")
    ->where("sources.user_id", $this->user->id)
    ->whereRaw("debts.date between " . self::period($first)[0] . " and " . self::period($start)[1])
    ->selectRaw("debts.source_id as source_id, sum(debts.amount::numeric) as total")
    ->groupBy("debts.source_id")
    ->pluck("total", "source_id")->all();
  }

  /** What arrives in each source from those who owe: by the calendar month of its date, like a transfer. */
  private function collectedBySource(string $first, string $last): array {
    return Collection::query()
    ->where("user_id", $this->user->id)
    ->whereRaw(self::calendarRange("collections.date", $first, $last))
    ->selectRaw("source_id, sum(amount::numeric) as total")
    ->groupBy("source_id")
    ->pluck("total", "source_id")->all();
  }

  /**
   * What the month adds to and takes off each category besides its expenses, in pesos (`[category id => amount]`): the loans billed
   * in it, less what was collected in it of loans and of parts of expenses, in the category of the loan or of the expense.
   */
  public function categoryAdjustments(string $start): array {
    $totals = [];
    $add = function ($rows, int $sign) use (&$totals) {
      foreach ($rows as $category => $total) {
        $totals[$category] = ($totals[$category] ?? 0.0) + $sign * (float) $total;
      }
    };

    $add(Debt::query()
    ->join("sources", "sources.id", "debts.source_id")
    ->where("sources.user_id", $this->user->id)
    ->whereNotNull("debts.category_id")
    ->whereRaw("debts.date between " . self::period($start)[0] . " and " . self::period($start)[1])
    ->selectRaw("debts.category_id as category, sum(debts.amount::numeric) as total")
    ->groupBy("debts.category_id")
    ->pluck("total", "category"), 1);

    $add(CollectionItem::query()
    ->join("collections", "collections.id", "collection_items.collection_id")
    ->join("debts", "debts.id", "collection_items.debt_id")
    ->leftJoin("expenses", "expenses.id", "debts.expense_id")
    ->where("collections.user_id", $this->user->id)
    ->whereRaw(self::calendarRange("collections.date", $start, $start))
    ->whereRaw("coalesce(expenses.category_id, debts.category_id) is not null")
    ->selectRaw("coalesce(expenses.category_id, debts.category_id) as category, sum(collection_items.amount::numeric) as total")
    ->groupByRaw("coalesce(expenses.category_id, debts.category_id)")
    ->pluck("total", "category"), -1);

    return $totals;
  }

  /** What is owed to the user as of the month starting at `$start`: what was recorded up to it less what was collected up to it. */
  private function pendingLent(string $start): float {
    return round(array_sum(array_column($this->lentAsOf($start), "pending")), 2);
  }

  /** @return array<int, array{debt: Debt, paid: float, pending: float}> */
  public function lentAsOf(string $start): array {
    $end = Carbon::parse($start)->endOfMonth()->toDateString();

    return ($this->lentRecords ??= $this->user->lent()->with(["items.collection", "expense:id,description,category_id"])->orderByDesc("date")->orderByDesc("id")->get())
    ->filter(fn(Debt $debt) => substr((string) $debt->date, 0, 10) <= $end)
    ->map(function (Debt $debt) use ($end) {
      $paid = round($debt->items->filter(fn($item) => substr((string) $item->collection->date, 0, 10) <= $end)->sum("amount"), 2);

      // What was forgiven is not owed from its date on; the months before keep showing it.
      $forgiven = $debt->forgiven !== null && substr((string) $debt->forgiven_on, 0, 10) <= $end ? $debt->forgiven : 0.0;

      return ["debt" => $debt, "paid" => $paid, "pending" => round(max(0.0, $debt->amount - $paid - $forgiven), 2)];
    })
    ->values()->all();
  }

  /**
   * What `GET /data` says is owed to the user, newest first: the records made up to the month that were made in it, still have
   * something left as of it or were collected in it. Like the debts, `paid` and `pending` are as of the month and `total_paid` and
   * `total_pending` count every collection.
   */
  public function lentOfMonth(string $start): array {
    $month = Carbon::parse($start)->startOfMonth();

    return collect($this->lentAsOf($start))
    ->filter(fn($row) => substr((string) $row["debt"]->date, 0, 10) >= $month->toDateString() || $row["pending"] >= 0.005
      || ($row["debt"]->forgiven_on !== null && Carbon::parse($row["debt"]->forgiven_on)->isSameMonth($month, true))
      || $row["debt"]->items->contains(fn($item) => Carbon::parse($item->collection->date)->isSameMonth($month, true)))
    ->map(function ($row) {
      $debt = $row["debt"];
      $total = round($debt->items->sum("amount"), 2);
      $left = round(max(0.0, $debt->amount - $total - ($debt->forgiven ?? 0.0)), 2);
      $payments = $debt->items->sortBy(fn($item) => [(string) $item->collection->date, $item->id])->values()->map(fn($item) => [
        "collection_id" => $item->collection_id,
        "date" => $item->collection->date,
        "amount" => $item->amount,
        "source_id" => $item->collection->source_id,
      ])->all();

      // A part of an expense has no words or category of its own: they are the expense's, as in the search.
      $own = $debt->only(["id", "person", "person_id", "amount", "parts", "date", "description", "source_id", "category_id", "expense_id", "forgiven", "forgiven_on"]);

      if ($debt->expense_id !== null) {
        $own["description"] ??= $debt->expense?->description;
        $own["category_id"] ??= $debt->expense?->category_id;
      }

      return $own + [
        "paid" => $row["paid"],
        "pending" => $row["pending"],
        "total_paid" => $total,
        "total_pending" => $left,
        "payments" => $payments,
        "next_part" => self::nextPart($debt->parts, $left, count($payments)),
      ];
    })
    ->values()->all();
  }

  /** Currency every amount is converted to (its rate is always 1). */
  public static function baseCurrency(): string {
    return config("expenses.currencies", ["MXN", "USD"])[0];
  }

  /** Pesos per unit of each currency the user has a rate for (the base one included). */
  public function rates(): array {
    return $this->rates ??= [self::baseCurrency() => 1.0] + $this->user->exchangeRates()->pluck("rate", "currency")->map(fn($rate) => (float) $rate)->all();
  }

  /** Currencies of the user's sources that have no exchange rate, so their amounts cannot be converted. */
  public function missingRates(): array {
    return array_values(array_unique(array_filter(
      $this->sourceCurrencies(),
      fn($currency) => !array_key_exists($currency, $this->rates()),
    )));
  }

  /** @return array<int, string> source id => currency */
  private function sourceCurrencies(): array {
    return $this->currencies ??= $this->user->sources()->pluck("currency", "id")->all();
  }

  /**
   * Adds up amounts by source (id => amount in the source's currency) in pesos. A source whose currency
   * has no rate adds nothing: `missingRates()` says that it happened.
   */
  private function toBase(array $amounts): float {
    $total = 0.0;

    foreach ($amounts as $source_id => $amount) {
      $rate = $this->rates()[$this->sourceCurrencies()[$source_id] ?? self::baseCurrency()] ?? null;

      if ($rate !== null) {
        $total += (float) $amount * $rate;
      }
    }

    return round($total, 2);
  }

  /**
   * Converts one amount of a source to pesos with the source's rate, or null when it has none.
   */
  public function convert(float $amount, int $source_id): ?float {
    $rate = $this->rates()[$this->sourceCurrencies()[$source_id] ?? self::baseCurrency()] ?? null;

    return $rate === null ? null : $amount * $rate;
  }

  /**
   * Position of every source (id => amount) up to the month starting at `$start`, or `null` when the
   * month is before the balance start (or absurdly far after it).
   */
  public function positions(string $start): ?array {
    if (array_key_exists($start, $this->positions)) {
      return $this->positions[$start];
    }

    $month = Carbon::parse($start);
    $balanceStart = $this->balanceStart();

    if ($month->lt($balanceStart) || $balanceStart->diffInMonths($month) > 120) {
      return $this->positions[$start] = null;
    }

    $first = $balanceStart->format("Y-m-d");
    $positions = $this->user->sources()->pluck("id")->mapWithKeys(fn($id) => [$id => 0.0])->all();

    $add = function (array $amounts, int $sign) use (&$positions) {
      foreach ($amounts as $source_id => $amount) {
        $positions[$source_id] += $sign * (float) $amount;
      }
    };

    $add($this->incomeBySource($first, $start), 1);

    for ($m = $balanceStart->copy(); $m->lte($month); $m->addMonth()) {
      $add($this->spentBySource($m->format("Y-m-d")), -1);
    }

    $add($this->loansBySource($first, $start), -1);
    $add($this->collectedBySource($first, $start), 1);

    $add($this->transfersOut($first, $start), -1);
    $add($this->transfersIn($first, $start), 1);

    // Cents only: drops the floating point noise of adding and subtracting many amounts.
    return $this->positions[$start] = array_map(fn($amount) => round($amount, 2), $positions);
  }

  /**
   * Totals of the month starting at `$start`, in pesos:
   * - `spent`, `income`: the month's own (income by source cutoff, like expenses).
   * - `cash`, `debt`: from the positions. `pending_instalments`: what the instalments already started
   *   will still bill. `pending_debts`: what is still owed to people for what they paid for the user (phase 3.10b), as of the month.
   *   `total_money = cash - debt - pending_instalments - pending_debts`, the running balance with
   *   every instalment purchase counted whole from its first period and every debt from the month it was made. All `null` before the
   *   balance start, and also when a source's currency has no rate.
   * - `budget`, `budget_carry`, `budget_left`: the monthly budget, what the previous months left over or
   *     owe (the carry, negative is debt) and what is left of the month, `budget + carry - spent` (negative
   *     when exceeded). All `null` without a budget and before the budget start month (the balance start
   *     unless the user sets another one); the carry and what is left also when a currency has no rate,
   *     because `spent` is then incomplete.
   * - `last_month_owed`, `last_month_paid`: what the cards still owe from earlier periods, and what the ones that are paid owed at the
   *   close of the previous month (see `lastMonth()`); `null` like `debt`.
   * - `missing_rates`: currencies in use without an exchange rate (their sources add nothing to `spent`
   *   and `income`).
   */
  public function totals(string $start): array {
    $totals = [
      "spent" => $this->spent($start),
      // Lent out this month and collected in it: the first is part of `spent` and the second is taken off it.
      "lent" => $this->toBase($this->loansBySource($start, $start)),
      "collected" => $this->toBase($this->collectedBySource($start, $start)),
      // What the recurring expenses bill this month: already part of `spent`, which it breaks down like the instalments.
      "recurring" => $this->toBase($this->recurringBilledBySource($start)),
      // What the expenses that pay debts bill this month: also part of `spent`, which it breaks down like `recurring`.
      "debt_payments" => $this->toBase($this->debtPaymentsBySource($start)),
      "income" => $this->toBase($this->incomeBySource($start, $start)),
      "cash" => null,
      "debt" => null,
      "pending_instalments" => null,
      "pending_debts" => null,
      // What is owed to the user as of the month: told apart, never part of the balance.
      "pending_lent" => $this->pendingLent($start),
      "total_money" => null,
      "last_month_owed" => null,
      "last_month_paid" => null,
      "budget" => Carbon::parse($start)->gte($this->budgetStart()) ? $this->budget() : null,
      "budget_carry" => null,
      "budget_left" => null,
      "missing_rates" => $this->missingRates(),
    ];

    if ($totals["budget"] !== null && ($budget = $this->budgetLeft($start)) !== null) {
      [$totals["budget_carry"], $totals["budget_left"]] = $budget;
    }

    if (($positions = $this->positions($start)) !== null && !$totals["missing_rates"]) {
      $cards = $this->user->sources()->whereNotNull("cutoff")->pluck("id")->all();
      $totals["debt"] = -$this->toBase(array_intersect_key($positions, array_flip($cards)));
      $totals["cash"] = $this->toBase(array_diff_key($positions, array_flip($cards)));
      $totals["pending_instalments"] = $this->toBase($this->pendingBySource($start));
      $totals["pending_debts"] = $this->pendingDebts($start);
      $totals["total_money"] = round($totals["cash"] - $totals["debt"] - $totals["pending_instalments"] - $totals["pending_debts"], 2);
      [$totals["last_month_owed"], $totals["last_month_paid"]] = $this->lastMonth($start, $cards);
    }

    return $totals;
  }

  /**
   * The debts the user has as of the month starting at `$start` (the ones made in that calendar month or before), each with what has been
   * paid and what is left, in pesos (a debt is in pesos): `paid` is the sum of the expenses linked to it that are billed up to that month (by
   * the cutoff of their source), converted with the rate of their source (one without a rate adds nothing), and `pending` is
   * `max(0, amount - paid)`, so paying more than owed leaves 0.
   *
   * @return array<int, array{debt: Debt, paid: float, pending: float}>
   */
  public function debtsAsOf(string $start): array {
    $debts = ($this->debts ??= $this->user->debts()->get())
    ->filter(fn(Debt $debt) => substr((string) $debt->date, 0, 10) <= Carbon::parse($start)->endOfMonth()->toDateString());

    if ($debts->isEmpty()) {
      return [];
    }

    $effective = "case expenses.next when true then date(expenses.date + interval '1 month') else expenses.date end";
    $paid = [];

    $rows = Expense::query()
    ->join("sources", "sources.id", "expenses.source_id")
    ->where("sources.user_id", $this->user->id)
    ->whereIn("expenses.debt_id", $debts->pluck("id")->all())
    ->whereRaw("$effective <= " . self::period($start)[1])
    ->selectRaw("expenses.debt_id as debt_id, expenses.source_id as source_id, sum(expenses.amount::numeric) as total")
    ->groupBy("expenses.debt_id", "expenses.source_id")
    ->get();

    foreach ($rows as $row) {
      $paid[$row->debt_id] = ($paid[$row->debt_id] ?? 0.0) + ($this->convert((float) $row->total, $row->source_id) ?? 0.0);
    }

    return $debts->map(fn(Debt $debt) => [
      "debt" => $debt,
      "paid" => round($paid[$debt->id] ?? 0.0, 2),
      "pending" => round(max(0.0, $debt->amount - ($paid[$debt->id] ?? 0.0)), 2),
    ])->values()->all();
  }

  /**
   * Every debt of the user, newest first, each with `paid` and `pending` (pesos) and its `payments`: the expenses linked to it, oldest first,
   * with their id, date, amount, description and source. Every payment counts here, also one that is billed later (`next` or a date to come).
   * A debt in `parts` has `next_part`, the number and the amount suggested for the next payment (`null` without parts or nothing left).
   *
   * @return array<int, array<string, mixed>>
   */
  public function allDebts(): array {
    $debts = $this->user->debts()->orderByDesc("date")->orderByDesc("id")->get();

    if ($debts->isEmpty()) {
      return [];
    }

    $linked = $this->linkedExpenses($debts->pluck("id")->all());
    // As of the last month anything happens in: no payment is billed later than the month of its date (a month more with `next`).
    $latest = $debts->map(fn(Debt $debt) => substr((string) $debt->date, 0, 10))
    ->concat($linked->map(fn(Expense $e) => Carbon::parse($e->date)->addMonthsNoOverflow($e->next ? 1 : 0)->format("Y-m-d")))
    ->push(Carbon::now()->format("Y-m-d"))
    ->max();
    $rows = collect($this->debtsAsOf(Carbon::parse($latest)->startOfMonth()->format("Y-m-d")))->keyBy(fn($row) => $row["debt"]->id);
    $payments = $linked->groupBy("debt_id");

    return $debts->map(fn(Debt $debt) => $debt->toArray() + [
      "paid" => $rows[$debt->id]["paid"],
      "pending" => $rows[$debt->id]["pending"],
      "payments" => ($payments[$debt->id] ?? collect())->map(fn(Expense $e) => $e->only(["id", "date", "amount", "description", "source_id"]))->values()->all(),
      "next_part" => self::nextPart($debt->parts, $rows[$debt->id]["pending"], count($payments[$debt->id] ?? [])),
    ])->values()->all();
  }

  /** What is left split between the parts still to pay, each payment made counting as one; past the last part it is all that is left. */
  private static function nextPart(?int $parts, float $pending, int $made): ?array {
    if ($parts === null || $pending < 0.005) {
      return null;
    }

    return ["number" => min($made + 1, $parts), "amount" => round($pending / max($parts - $made, 1), 2)];
  }

  /**
   * The debts of `GET /data` for the month starting at `$start`, newest first: the ones made up to that month that were made in it, still have
   * something left as of it or have a payment billed in it (so the form of that payment finds its debt). `paid` and `pending` are as of that
   * month, which is what the table shows; `total_paid` and `total_pending` count every payment, which is what the forms need.
   *
   * @return array<int, array<string, mixed>>
   */
  public function debtsOfMonth(string $start): array {
    $month = Carbon::parse($start)->startOfMonth();
    $rows = collect($this->debtsAsOf($start))->keyBy(fn($row) => $row["debt"]->id);

    if ($rows->isEmpty()) {
      return [];
    }

    $paidNow = $this->linkedExpenses($rows->keys()->all())
    ->filter(fn(Expense $e) => self::recurringFirstPeriod($e->cutoff, $e->date, (bool) $e->next)->isSameMonth($month, true))
    ->pluck("debt_id")->flip();

    return collect($this->allDebts())
    ->filter(function (array $debt) use ($rows, $paidNow, $month) {
      if (!isset($rows[$debt["id"]])) {
        return false;
      }

      return substr((string) $debt["date"], 0, 10) >= $month->toDateString() || $rows[$debt["id"]]["pending"] >= 0.005 || isset($paidNow[$debt["id"]]);
    })
    ->map(fn(array $debt) => array_merge($debt, [
      "paid" => $rows[$debt["id"]]["paid"],
      "pending" => $rows[$debt["id"]]["pending"],
      "total_paid" => $debt["paid"],
      "total_pending" => $debt["pending"],
    ]))
    ->values()->all();
  }

  /** The expenses that pay any of those debts, oldest first, each with the `cutoff` of its source. */
  private function linkedExpenses(array $debtIds) {
    return Expense::query()
    ->join("sources", "sources.id", "expenses.source_id")
    ->where("sources.user_id", $this->user->id)
    ->whereIn("expenses.debt_id", $debtIds)
    ->orderBy("expenses.date")->orderBy("expenses.id")
    ->get(["expenses.id", "expenses.date", "expenses.next", "expenses.amount", "expenses.description", "expenses.source_id", "expenses.debt_id", "sources.cutoff"])
    ->makeVisible("source_id");
  }

  /** What is still owed to people as of the month starting at `$start`, in pesos (see `debtsAsOf()`). */
  private function pendingDebts(string $start): float {
    return round(array_sum(array_column($this->debtsAsOf($start), "pending")), 2);
  }

  /**
   * What the cards owe from earlier periods, in pesos, as `[owed, paid]`. For each card, what it owed at the close of the previous
   * month (`previous_balance`) less the payments (transfers that arrive) of the month starting at `$start`, never below 0 (a payment
   * bigger than the debt goes to this month's charges): the cards that still owe something add that to `owed`, and the ones that are
   * paid add what they owed at the close of the previous month to `paid`. It is the sum of what each card says in its chips
   * (`Last month owed` and `Last month paid`), so the clients show the same figures per card and in total. A card in the balance start
   * month has no previous month and adds nothing.
   */
  private function lastMonth(string $start, array $cards): array {
    $previous = $this->positions(Carbon::parse($start)->subMonth()->format("Y-m-d"));

    if ($previous === null) {
      return [0.0, 0.0];
    }

    $in = $this->transfersIn($start, $start);

    // What someone pays straight into a card is a payment to it too.
    foreach ($this->collectedBySource($start, $start) as $source_id => $total) {
      $in[$source_id] = (float) ($in[$source_id] ?? 0) + (float) $total;
    }
    $out = $this->transfersOut($start, $start);
    $owed = [];
    $paid = [];

    foreach ($cards as $id) {
      $debt = max(0.0, -($previous[$id] ?? 0.0));
      $left = max(0.0, -(($previous[$id] ?? 0.0) + (float) ($in[$id] ?? 0) - (float) ($out[$id] ?? 0)));

      if ($left > 0.005) {
        $owed[$id] = $left;
      } elseif ($debt > 0.005) {
        $paid[$id] = $debt;
      }
    }

    return [$this->toBase($owed), $this->toBase($paid)];
  }

  /**
   * The first and the last month (`Y-m-d` of its first day) the user can look at, as `["first" => ..., "last" => ...]`.
   * The first is the month of the oldest expense, or the balance start (and the budget start, when there is a budget)
   * if that is earlier; the last is the month the last expense is billed in, counting the instalments that are still
   * to come (an expense in 12 instalments reaches 11 months past its first period), and never before the current
   * month. Months are those of the billing periods of each source, like `billedIn()`. With no expenses it is the
   * current month for both.
   */
  /**
   * How far the recurring expenses that still go on reach, for the range: six months ahead of the current one, so a month with
   * an instalment that is still far away shows them, and the period of the next charge of each one (a yearly one reaches its next
   * year). They never stretch it further by themselves, and one that already ended only reaches its last charge.
   *
   * @return array<int, Carbon>
   */
  private function recurringReach(Carbon $now): array {
    $reach = [];

    $rules = Expense::query()
    ->join("sources", "sources.id", "expenses.source_id")
    ->where("sources.user_id", $this->user->id)
    ->whereNotNull("expenses.recurs_every")
    ->select("expenses.*", "sources.cutoff as source_cutoff")
    ->get();

    foreach ($rules as $rule) {
      $cutoff = $rule->source_cutoff;

      if ($rule->ends_on !== null) {
        $ended = self::recurringLastPeriod($cutoff, $rule->date, (bool) $rule->next, $rule->recurs_every, $rule->ends_on);
        $reach[] = $ended ? Carbon::parse("$ended-01") : null;

        if (Carbon::parse($rule->ends_on)->lt($now)) {
          continue;
        }
      }

      $reach[] = $now->copy()->addMonths(6);

      // The next charge from this month on.
      $first = self::recurringFirstPeriod($cutoff, $rule->date, (bool) $rule->next);
      $distance = max(0, ($now->year - $first->year) * 12 + $now->month - $first->month);
      $next = $first->copy()->addMonths((int) (ceil($distance / $rule->recurs_every) * $rule->recurs_every));

      if (self::recurringCharge($rule, $cutoff, $next->format("Y-m-d")) !== null) {
        $reach[] = $next;
      }
    }

    return array_values(array_filter($reach));
  }

  public function range(): array {
    $effective = "case expenses.next when true then date(expenses.date + interval '1 month') else expenses.date end";
    $label = "date_trunc('month', ($effective) - coalesce(sources.cutoff, 0) * interval '1 day')";

    $row = Expense::query()
    ->join("sources", "sources.id", "expenses.source_id")
    ->where("sources.user_id", $this->user->id)
    ->selectRaw("min($label) as first, max($label + (coalesce(expenses.instalments, 1) - 1) * interval '1 month') as last")
    ->first();

    $now = Carbon::now()->startOfMonth();

    $firsts = array_filter([
      $row?->first ? Carbon::parse($row->first)->startOfMonth() : null,
      $this->balanceStart(),
      $this->budget() !== null ? $this->budgetStart() : null,
    ]);

    $moved = Debt::query()->join("sources", "sources.id", "debts.source_id")->where("sources.user_id", $this->user->id)
    ->selectRaw("min(debts.date - coalesce(sources.cutoff, 0)) as first, max(debts.date - coalesce(sources.cutoff, 0)) as last")->toBase()->first();
    $collected = Collection::query()->where("user_id", $this->user->id)->selectRaw("min(date) as first, max(date) as last")->toBase()->first();
    // What was already lent has no source and is listed by its date.
    $noted = $this->user->lent()->whereNull("source_id")->whereNull("expense_id")->selectRaw("min(date) as first, max(date) as last")->toBase()->first();
    $other = array_map(
      fn($date) => Carbon::parse($date)->startOfMonth(),
      array_filter([$moved->first, $moved->last, $collected->first, $collected->last, $noted->first, $noted->last])
    );

    $first = collect($firsts)->concat($other)->push($now)->min();
    $last = collect([$row?->last ? Carbon::parse($row->last)->startOfMonth() : null, $now, ...$this->recurringReach($now), ...$other])->filter()->max();

    return ["first" => $first->format("Y-m-d"), "last" => $last->format("Y-m-d")];
  }

  /**
   * The totals of every month of the `range()`, oldest first (each is `totals()` plus its `month`). The months after
   * the current one are a projection: what the expenses already registered (the instalments to come and the `next`
   * ones) still bill, with no new income. `spent` is only that; the budget (`budget_carry`, `budget_left`) also
   * assumes the recent spending pace (`spendingPace()`) on top of it each month, and builds on what the current month
   * leaves. `spent` covers every month with expenses while the rest only has values from the balance start on, as in
   * `totals()`. At most 120 months, the last ones; none when the range starts after it ends.
   */
  public function history(): array {
    $range = $this->range();
    $from = Carbon::parse($range["first"]);
    $to = Carbon::parse($range["last"]);

    if ($from->gt($to)) {
      return [];
    }

    if ($from->diffInMonths($to) > 119) {
      $from = $to->copy()->subMonths(119);
    }

    $months = [];
    $this->preloadBilled($from->format("Y-m-d"), $to->format("Y-m-d"));

    for ($m = $from->copy(); $m->lte($to); $m->addMonth()) {
      $months[] = ["month" => $m->format("Y-m-d")] + $this->totals($m->format("Y-m-d"));
    }

    return $this->projectBudget($months);
  }

  /**
   * Asks at once, for every month from `$first` to `$last`, what `spentBySource()`, `recurringBilledBySource()` and
   * `debtPaymentsBySource()` would ask month by month, and leaves it where they look for it.
   */
  private function preloadBilled(string $first, string $last): void {
    for ($m = Carbon::parse($first); $m->lte(Carbon::parse($last)); $m->addMonth()) {
      $month = $m->format("Y-m-d");
      $this->spent[$month] = $this->recurringBilled[$month] = $this->debtPaid[$month] = [];
    }

    $query = Expense::query()
    ->join("sources", "sources.id", "expenses.source_id")
    ->where("sources.user_id", $this->user->id)
    ->crossJoin(DB::raw("(select generate_series('$first'::date, '$last'::date, interval '1 month')::date as month) as months"));

    $rows = self::billedInMonth($query, "months.month")
    ->selectRaw("to_char(months.month, 'YYYY-MM-DD') as month, expenses.source_id as source_id,
      sum(case when expenses.instalments is null then expenses.amount::numeric else round(expenses.amount::numeric / expenses.instalments, 2) end) as spent,
      sum(expenses.amount::numeric) filter (where expenses.recurs_every is not null) as recurring,
      sum(expenses.amount::numeric) filter (where expenses.debt_id is not null) as paid")
    ->groupBy("months.month", "expenses.source_id")
    ->toBase()
    ->get();

    foreach ($rows as $row) {
      $this->spent[$row->month][$row->source_id] = $row->spent;

      // Like the queries of one month, a source with none of them is not in the array.
      if ($row->recurring !== null) {
        $this->recurringBilled[$row->month][$row->source_id] = $row->recurring;
      }

      if ($row->paid !== null) {
        $this->debtPaid[$row->month][$row->source_id] = $row->paid;
      }
    }
  }

  /**
   * The months of `history()` with the budget of those after the current one projected at the recent pace: each leaves
   * `budget + carry - (what is registered for it + the pace)`, starting from what the current month leaves. Months
   * are left as they come when there is no budget or the current month has no `budget_left` (it has not started, or
   * a currency has no rate).
   */
  private function projectBudget(array $months): array {
    $budget = $this->budget();
    $now = Carbon::now()->startOfMonth();

    if ($budget === null) {
      return $months;
    }

    $pace = $this->spendingPace();
    $carry = null;

    foreach ($months as $i => $row) {
      $month = Carbon::parse($row["month"]);

      if ($month->eq($now)) {
        $carry = $row["budget_left"];
      } elseif ($month->gt($now) && $carry !== null) {
        $left = round($budget + $carry - ($this->netSpent($row["month"]) + $pace), 2);
        $months[$i]["budget"] = $budget;
        $months[$i]["budget_carry"] = $carry;
        $months[$i]["budget_left"] = $left;
        $carry = $left;
      }
    }

    return $months;
  }

  /**
   * What the user spends in a month on top of the instalments and the recurring expenses: the median of the last 3 months that
   * are over (the current one is not), each one as its spent minus the monthly share of the instalments and the charges of the
   * recurring expenses, in pesos. Those are not part of it because the projection already has them month by month (adding them
   * again would count them twice), and the median because one month with a one-off purchase must not move it.
   * - With months the budget was active in (from its start on) only those count, with the net spent: it is what the
   *   budget really took, and what came before it (an opening balance, a salary) was not meant to give anything back.
   * - Without any yet (the budget started this month, or has not started) it falls back on the last months over that
   *   have data, with the gross spent, without taking incomes off, so the projection does not assume no spending.
   * Zero when there is no month at all or a currency has no rate.
   */
  public function spendingPace(): float {
    if ($this->missingRates()) {
      return 0.0;
    }

    $now = Carbon::now()->startOfMonth();
    $budgetStart = $this->budgetStart();
    $first = Carbon::parse($this->range()["first"]);
    $over = [];

    for ($m = $now->copy()->subMonths(3); $m->lt($now); $m->addMonth()) {
      $over[] = $m->copy();
    }

    $active = array_filter($over, fn (Carbon $m) => $m->gte($budgetStart));
    $months = $active ?: array_filter($over, fn (Carbon $m) => $m->gte($first));

    $paces = array_map(function (Carbon $m) use ($active) {
      $key = $m->format("Y-m-d");
      $spent = $active ? $this->netSpent($key) : $this->spent($key);

      return $spent - $this->toBase($this->instalmentsBilledBySource($key)) - $this->toBase($this->recurringBilledBySource($key));
    }, array_values($months));

    if (!$paces) {
      return 0.0;
    }

    sort($paces);
    $middle = intdiv(count($paces), 2);

    return round(count($paces) % 2 ? $paces[$middle] : ($paces[$middle - 1] + $paces[$middle]) / 2, 2);
  }

  /** What the recurring expenses bill in the period starting at `$start` (id => amount in the source's currency). */
  private function recurringBilledBySource(string $start): array {
    if (array_key_exists($start, $this->recurringBilled)) {
      return $this->recurringBilled[$start];
    }

    $query = Expense::query()
    ->join("sources", "sources.id", "expenses.source_id")
    ->where("sources.user_id", $this->user->id)
    ->whereNotNull("expenses.recurs_every");

    return $this->recurringBilled[$start] = self::billedIn($query, $start)
    ->selectRaw("expenses.source_id as source_id, coalesce(sum(expenses.amount::numeric), 0) as total")
    ->groupBy("expenses.source_id")
    ->pluck("total", "source_id")->all();
  }

  /** What the expenses that pay debts bill in the period starting at `$start` (id => amount in the source's currency). */
  private function debtPaymentsBySource(string $start): array {
    if (array_key_exists($start, $this->debtPaid)) {
      return $this->debtPaid[$start];
    }

    $query = Expense::query()
    ->join("sources", "sources.id", "expenses.source_id")
    ->where("sources.user_id", $this->user->id)
    ->whereNotNull("expenses.debt_id");

    return $this->debtPaid[$start] = self::billedIn($query, $start)
    ->selectRaw("expenses.source_id as source_id, coalesce(sum(expenses.amount::numeric), 0) as total")
    ->groupBy("expenses.source_id")
    ->pluck("total", "source_id")->all();
  }

  /** What the instalments bill in the period starting at `$start` (id => rounded shares in the source's currency). */
  private function instalmentsBilledBySource(string $start): array {
    $query = Expense::query()
    ->join("sources", "sources.id", "expenses.source_id")
    ->where("sources.user_id", $this->user->id)
    ->whereNotNull("expenses.instalments");

    return self::billedIn($query, $start)
    ->selectRaw("expenses.source_id as source_id, coalesce(sum(round(expenses.amount::numeric / expenses.instalments, 2)), 0) as total")
    ->groupBy("expenses.source_id")
    ->pluck("total", "source_id")->all();
  }

  /**
   * What the instalments already started by the period starting at `$start` will still bill after it
   * (id => amount in the source's currency): each one's rounded share times the periods left. The
   * balance subtracts it up front, so a purchase in instalments weighs all at once from its first
   * period instead of month by month. The positions of the sources do not include it: a card paid
   * with its statement still ends at zero.
   */
  private function pendingBySource(string $start): array {
    $effective = "case expenses.next when true then date(expenses.date + interval '1 month') else expenses.date end";
    $periodEnd = self::period($start)[1];
    $laterStart = "date(date_trunc('month', '$start'::date + interval '1 month' * later.n)::date + coalesce(sources.cutoff, 0))";

    return Expense::query()
    ->join("sources", "sources.id", "expenses.source_id")
    ->where("sources.user_id", $this->user->id)
    ->whereNotNull("expenses.instalments")
    ->crossJoin(DB::raw("generate_series(1, expenses.instalments - 1) as later(n)"))
    ->whereRaw("$effective <= $periodEnd")
    ->whereRaw("$laterStart <= date($effective + interval '1 month' * (expenses.instalments - 1))")
    ->selectRaw("expenses.source_id as source_id, sum(round(expenses.amount::numeric / expenses.instalments, 2)) as total")
    ->groupBy("expenses.source_id")
    ->pluck("total", "source_id")->all();
  }

  /**
   * What each source bills in the period starting at `$start`: cash expenses plus the monthly share of
   * instalments. Each share is rounded to cents, as the bank bills it, so paying a statement leaves no
   * stray cent (the web and the app round the same way).
   */
  private function spentBySource(string $start): array {
    if (array_key_exists($start, $this->spent)) {
      return $this->spent[$start];
    }

    $query = Expense::query()
    ->join("sources", "sources.id", "expenses.source_id")
    ->where("sources.user_id", $this->user->id);

    return $this->spent[$start] = self::billedIn($query, $start)
    ->selectRaw("expenses.source_id as source_id, coalesce(sum(case when expenses.instalments is null then expenses.amount::numeric else round(expenses.amount::numeric / expenses.instalments, 2) end), 0) as total")
    ->groupBy("expenses.source_id")
    ->pluck("total", "source_id")->all();
  }

  /** Incomes of each source from the period starting at `$first` to the one starting at `$last`, both included. */
  private function incomeBySource(string $first, string $last): array {
    return Income::query()
    ->join("sources", "sources.id", "incomes.source_id")
    ->where("sources.user_id", $this->user->id)
    ->whereRaw("incomes.date between " . self::period($first)[0] . " and " . self::period($last)[1])
    ->selectRaw("incomes.source_id as source_id, sum(incomes.amount) as total")
    ->groupBy("incomes.source_id")
    ->pluck("total", "source_id")->all();
  }

  /** Incomes of each source in the period starting at `$start` that count for the budget (not `skip_budget`). */
  private function budgetIncomeBySource(string $start): array {
    if (array_key_exists($start, $this->budgetIncomes)) {
      return $this->budgetIncomes[$start];
    }

    return $this->budgetIncomes[$start] = Income::query()
    ->join("sources", "sources.id", "incomes.source_id")
    ->where("sources.user_id", $this->user->id)
    ->where("incomes.skip_budget", false)
    ->whereRaw("incomes.date between " . self::period($start)[0] . " and " . self::period($start)[1])
    ->selectRaw("incomes.source_id as source_id, sum(incomes.amount) as total")
    ->groupBy("incomes.source_id")
    ->pluck("total", "source_id")->all();
  }

  /**
   * What leaves each source in transfers. Transfers count by the calendar month of their date on both
   * ends (the money moves that day), not by the cutoff of either source: otherwise a payment dated
   * between the two cutoffs would change the balance of that month.
   */
  private function transfersOut(string $first, string $last): array {
    return Transfer::query()
    ->join("sources", "sources.id", "transfers.from_source_id")
    ->where("sources.user_id", $this->user->id)
    ->whereRaw(self::calendarRange("transfers.date", $first, $last))
    ->selectRaw("transfers.from_source_id as source_id, sum(transfers.amount) as total")
    ->groupBy("transfers.from_source_id")
    ->pluck("total", "source_id")->all();
  }

  /** What arrives in each source in transfers (the received amount, or the sent one when there is none). */
  private function transfersIn(string $first, string $last): array {
    return Transfer::query()
    ->join("sources", "sources.id", "transfers.to_source_id")
    ->where("sources.user_id", $this->user->id)
    ->whereRaw(self::calendarRange("transfers.date", $first, $last))
    ->selectRaw("transfers.to_source_id as source_id, sum(coalesce(transfers.received_amount, transfers.amount)) as total")
    ->groupBy("transfers.to_source_id")
    ->pluck("total", "source_id")->all();
  }

  /** SQL for `$column` being in the calendar months from the one starting at `$first` to the one starting at `$last`. */
  public static function calendarRange(string $column, string $first, string $last): string {
    return "$column >= '$first'::date and $column < date('$last'::date + interval '1 month')";
  }
}
