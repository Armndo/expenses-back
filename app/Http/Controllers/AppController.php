<?php

namespace App\Http\Controllers;

use App\Models\Collection;
use App\Models\Category;
use App\Models\Debt;
use App\Models\Transfer;
use App\Models\User;
use App\Services\Summary;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AppController extends Controller
{
  public function __invoke(Request $request) {
    $user = User::find(Auth::user()->id);
    $date = isset($request->date) ? new Carbon($request->date) : Carbon::now();
    $date->day = 1;
    $start = $date->format("Y-m-d");

    [$periodStart, $periodEnd] = Summary::period($start);

    $sources = $user->sources()
    ->with([
      "expenses" => fn(HasMany $query) =>
        $query->select("expenses.*")
        ->join("sources", "sources.id", "expenses.source_id")
        ->tap(fn($q) => Summary::billedIn($q, $start))
        ->with("shares.items")
        ->orderByDesc("expenses.date")
        ->orderByDesc("expenses.id"),
      "incomes" => fn(HasMany $query) =>
        $query->select("incomes.*")
        // The excess of a collection carries it: the clients edit that one instead of the income.
        ->with(["collection.contact", "collection.income"])
        ->join("sources", "sources.id", "incomes.source_id")
        ->whereRaw("incomes.date between $periodStart and $periodEnd")
        ->orderByDesc("incomes.date")
        ->orderByDesc("incomes.id"),
      // Loans bill by the cutoff, like expenses; collections count by calendar month, like transfers.
      "loans" => fn(HasMany $query) =>
        $query->select("debts.*")
        ->with("items")
        ->join("sources", "sources.id", "debts.source_id")
        ->whereRaw("debts.date between $periodStart and $periodEnd")
        ->orderByDesc("debts.date")
        ->orderByDesc("debts.id"),
      "collections" => fn(HasMany $query) =>
        $query->whereRaw(Summary::calendarRange("collections.date", $start, $start))
        ->with(["contact", "income"])
        ->orderByDesc("date")
        ->orderByDesc("id"),
      "outgoingTransfers" => fn(HasMany $query) =>
        $query->select("transfers.*")
        ->whereRaw(Summary::calendarRange("transfers.date", $start, $start))
        ->with("to:id,name"),
      "incomingTransfers" => fn(HasMany $query) =>
        $query->select("transfers.*")
        ->whereRaw(Summary::calendarRange("transfers.date", $start, $start))
        ->with("from:id,name"),
    ])
    ->withCount([
      "incomes" => fn(Builder $query) =>
        // Correlated subquery: `sources` is the outer table, no join needed.
        $query->whereRaw("incomes.date between $periodStart and $periodEnd")
    ])
    // Whether the source has any movement at all (not only this month's): the clients lock the kind of a source that has some.
    ->withExists(["expenses as has_expenses", "incomes as has_incomes", "outgoingTransfers as has_outgoing", "incomingTransfers as has_incoming", "loans as has_loans", "collections as has_collections"])
    ->orderBy("sources.id")
    ->get();

    $source_ids = $sources->pluck("id");

    $summary = new Summary($user);
    $positions = $summary->positions($start);
    // Position at the close of the previous month (null before the balance start): clients use it to tell
    // whether a card carries debt from earlier periods.
    $previous = $summary->positions(Carbon::parse($start)->subMonth()->format("Y-m-d"));

    $items = $sources->map(function ($source) use ($positions, $previous, $start) {
      // A recurring expense and an instalment are the same row in every month they bill: `occurrence_date` is the date of this month's charge.
      $source->expenses->each(function ($e) use ($source, $start) {
        // `paid` and `pending` count every collection, so a row can say who still owes its part.
        $shares = $e->shares->map(fn($share) => $share->only(["person", "person_id", "amount"]) + $this->owed($share))->all();
        $e->unsetRelation("shares");
        $e->setAttribute("shares", $shares);

        if ($e->recurs_every !== null) {
          $e->setAttribute("occurrence_date", Summary::recurringCharge($e, $source->cutoff, $start));
        } elseif ($e->instalments !== null) {
          $e->setAttribute("occurrence_date", Summary::instalmentCharge($e, $source->cutoff, $start));
        }
      });
      [$instalments, $regular] = $source->expenses->partition(fn($e) => !is_null($e->instalments));
      $transfers = $source->outgoingTransfers->map(fn($t) => $this->transferItem($t, "out"))
        ->concat($source->incomingTransfers->map(fn($t) => $this->transferItem($t, "in")))
        ->sortBy([["date", "desc"], ["id", "desc"]])->values();
      $arr = $source->toArray();
      unset($arr["outgoing_transfers"], $arr["incoming_transfers"]);
      $arr["has_movements"] = $source->has_expenses || $source->has_incomes || $source->has_outgoing || $source->has_incoming || $source->has_loans || $source->has_collections;
      unset($arr["has_expenses"], $arr["has_incomes"], $arr["has_outgoing"], $arr["has_incoming"], $arr["has_loans"], $arr["has_collections"]);
      // A loan carries what its form and its row need, also when `lent` does not list it (one dated past the month it bills in).
      $arr["loans"] = $source->loans->map(fn($loan) => $loan->only(["id", "person", "person_id", "amount", "parts", "date", "description", "category_id", "forgiven", "forgiven_on"]) + $this->owed($loan))->all();
      $arr["collections"] = $source->collections->map(fn($c) => $this->deposit($c))->all();
      $arr["incomes"] = $source->incomes->map(fn($income) => $income->makeHidden("collection")->toArray()
        + ["collection" => $income->collection ? $this->deposit($income->collection) : null])->all();
      $arr["expenses"] = $regular->values()->toArray();
      $arr["expenses_count"] = $regular->count();
      $arr["instalments"] = $instalments->values()->toArray();
      $arr["instalments_count"] = $instalments->count();
      $arr["transfers"] = $transfers->all();
      $arr["transfers_count"] = $transfers->count();
      $arr["balance"] = $positions[$source->id] ?? null;
      $arr["previous_balance"] = $previous[$source->id] ?? null;

      return $arr;
    })->toArray();

    $categories = $user->categories()
    ->orderBy("order")
    ->orderBy("name")
    ->with([
      "expenses" => fn(HasMany $query) =>
        $query->select("expenses.*")
        ->whereIn("expenses.source_id", $source_ids)
        ->join("sources", "sources.id", "expenses.source_id")
        ->tap(fn($q) => Summary::billedIn($q, $start))
    ])
    ->get();

    $adjustments = $summary->categoryAdjustments($start);

    foreach ($categories as $category) {
      [$instalments, $regular] = $category->expenses->partition(fn($e) => !is_null($e->instalments));
      $category->expenses_count = $regular->count() + $instalments->count();
      // In pesos: an expense of a source in another currency counts with that currency's rate.
      $category->expenses_sum_amount = round(
        $regular->sum(fn($e) => $summary->convert($e->amount, $e->source_id) ?? 0)
        + $instalments->sum(fn($e) => $summary->convert(Summary::share($e->amount, $e->instalments), $e->source_id) ?? 0)
        // Loans add and collections take off (both in pesos).
        + ($adjustments[$category->id] ?? 0),
        2
      );
      $category->makeHidden(["expenses"]);
    }

    return [
      "sources" => $items,
      "categories" => $categories,
      "summary" => $summary->totals($start),
      // The debts made this month, which the table shows in a column of their own (a debt has no source).
      "debts" => $summary->debtsOfMonth($start),
      // What is owed to the user.
      "lent" => $summary->lentOfMonth($start),
      // Everyone, for the suggestions of the forms. One `in_use` has debts or collections, so it cannot be deleted (`PersonController`).
      "people" => $user->people()->withExists(["debts", "collections"])->orderByRaw("lower(name)")->get()
        ->map(fn($person) => ["id" => $person->id, "name" => $person->name, "in_use" => $person->debts_exists || $person->collections_exists]),
      "range" => $summary->range(),
      // Pesos per unit of every currency with a rate (the base currency, always 1, is left out).
      "rates" => (object) array_diff_key($summary->rates(), [Summary::baseCurrency() => 1]),
    ];
  }

  /** A collection as its row and its form need it. */
  private function deposit(Collection $c): array {
    return [
      "id" => $c->id, "person" => $c->contact->name, "person_id" => $c->person_id, "source_id" => $c->source_id, "amount" => $c->amount,
      "date" => $c->date, "description" => $c->description,
      // What the deposit had over what was owed, saved as an income: an edit sends the whole deposit again.
      "excess" => $c->income?->amount ?? 0,
      "skip_budget" => $c->income?->skip_budget ?? false,
      // The record it was for; null when it was for a person.
      "debt_id" => $c->debt_id,
    ];
  }

  /** What has been collected of a record owed to the user and what is left of it, with its `items` loaded. */
  private function owed(Debt $debt): array {
    $paid = round($debt->items->sum("amount"), 2);

    return ["paid" => $paid, "pending" => round(max(0.0, $debt->amount - $paid - ($debt->forgiven ?? 0.0)), 2)];
  }

  /** A transfer as seen from one of its two sources: signed amount in that source's currency and the other end. */
  private function transferItem(Transfer $transfer, string $direction): array {
    $out = $direction === "out";
    $counterpart = $out ? $transfer->to : $transfer->from;
    $item = $transfer->toArray();
    unset($item["to"], $item["from"]);

    return $item + [
      "direction" => $direction,
      "signed_amount" => $out ? -$transfer->amount : ($transfer->received_amount ?? $transfer->amount),
      "counterpart_id" => $counterpart->id,
      "counterpart_name" => $counterpart->name,
    ];
  }
}
