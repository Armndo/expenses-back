<?php

namespace App\Http\Controllers;

use App\Models\Debt;
use App\Models\Expense;
use App\Models\User;
use App\Services\Summary;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The debts of the user (phase 3.10b): what they owe to a person for something that person paid for them. A debt is not an expense and
 * touches no account; it is paid with ordinary expenses linked to it (`expenses.debt_id`), which count as spending when they are paid.
 * The errors are a 400 with the body `"error"`, as in the other controllers.
 */
class DebtController extends Controller
{
  /** The debts, newest first, each with what has been paid, what is left and its payments, counting every payment registered. */
  public function index() {
    $user = User::find(Auth::user()->id);

    return response()->json(["debts" => $this->present($user)]);
  }

  /**
   * Creates a debt. With `from_expense_id` it converts an expense of the user into the debt: the debt takes the amount, date and description
   * of the expense (anything the request sends instead wins) and the expense is deleted, in one transaction. A debt has no category: its
   * payments are expenses and each one has its own. Only a plain
   * expense, not a refund, and not one that already pays a debt, can be converted; the debt is in pesos, so the expense of a source
   * in another currency needs the `amount` in pesos. The answer has `expense_period` (`YYYY-MM`) with the billing month the expense was in.
   */
  public function store(Request $request) {
    $user = User::find(Auth::user()->id);
    $expense = null;

    if ($request->filled("from_expense_id")) {
      $expense = Expense::query()
      ->whereHas("source", fn($q) => $q->where("user_id", $user->id))
      ->with("source")
      ->find($request->input("from_expense_id"));

      if (!$expense || $expense->instalments !== null || $expense->recurs_every !== null || $expense->debt_id !== null || $expense->amount <= 0
        || ($expense->source->currency !== Summary::baseCurrency() && !$request->has("amount"))) {
        return response()->json("error", 400);
      }
    }

    $pick = fn(string $key, mixed $fromExpense) => $request->has($key) ? $request->input($key) : $fromExpense;
    $data = [
      "person" => $request->input("person"),
      "amount" => $pick("amount", $expense?->amount),
      "currency" => $request->input("currency", Summary::baseCurrency()),
      "date" => $pick("date", $expense ? substr((string) $expense->date, 0, 10) : null),
      "description" => $pick("description", $expense?->description),
    ];

    if (!$this->valid($data)) {
      return response()->json("error", 400);
    }

    try {
      $debt = DB::transaction(function () use ($user, $data, $expense) {
        $debt = $user->debts()->create($data);
        $expense?->delete();

        return $debt;
      });
    } catch (Exception $e) {
      return response()->json("error", 400);
    }

    $answer = $this->find($user, $debt->id);

    if ($expense) {
      $answer["expense_period"] = Summary::expensePeriods($expense->source->cutoff, $expense->date, (bool) $expense->next, null)[0];
    }

    return response()->json($answer, 201);
  }

  public function update(Request $request, $debt_id) {
    $user = User::find(Auth::user()->id);
    $debt = $user->debts()->find($debt_id);

    if (!$debt) {
      return response()->json("error", 400);
    }

    $data = [];

    foreach (["person", "amount", "currency", "date", "description"] as $key) {
      $data[$key] = $request->has($key) ? $request->input($key) : $debt->{$key};
    }

    $data["date"] = substr((string) $data["date"], 0, 10);

    if (!$this->valid($data)) {
      return response()->json("error", 400);
    }

    try {
      $debt->fill($data)->save();
    } catch (Exception $e) {
      return response()->json("error", 400);
    }

    return response()->json($this->find($user, $debt->id));
  }

  /** Deleting a debt leaves its payments as the ordinary expenses they are (`expenses.debt_id` goes to null). */
  public function destroy($debt_id) {
    $user = User::find(Auth::user()->id);
    $debt = $user->debts()->find($debt_id);

    if (!$debt) {
      return response()->json("error", 400);
    }

    try {
      $debt->delete();
    } catch (Exception $e) {
      return response()->json("error", 400);
    }
  }

  /**
   * A person, an amount above zero, a real date, a description that is text or nothing and pesos (the only currency of a debt for now).
   */
  private function valid(array $data): bool {
    $person = $data["person"];
    $date = $data["date"];

    return is_string($person) && trim($person) !== "" && mb_strlen($person) <= 255
      && is_numeric($data["amount"]) && (float) $data["amount"] > 0
      && $data["currency"] === Summary::baseCurrency()
      && is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $p) === 1 && checkdate((int) $p[2], (int) $p[3], (int) $p[1])
      && ($data["description"] === null || is_string($data["description"]));
  }

  /** One debt as `present()` gives it. */
  private function find(User $user, int $id): array {
    return collect($this->present($user))->firstWhere("id", $id);
  }

  /**
   * The debts of the user, newest first, each with `paid` and `pending` (pesos) and its `payments`: the expenses linked to it, oldest first,
   * with their id, date, amount, description and source. Unlike the months of `/data`, every payment counts here, also one that is billed
   * later (`next` or a date to come): the forms use it to say how much is still to be paid.
   */
  private function present(User $user): array {
    $debts = $user->debts()->orderByDesc("date")->orderByDesc("id")->get();

    if ($debts->isEmpty()) {
      return [];
    }

    $linked = Expense::query()
    ->whereIn("debt_id", $debts->pluck("id")->all())
    ->orderBy("date")->orderBy("id")
    ->get(["id", "date", "next", "amount", "description", "source_id", "debt_id"])
    ->makeVisible("source_id");

    // As of the last month anything happens in: no payment is billed later than the month of its date (a month more with `next`).
    $latest = $debts->map(fn(Debt $debt) => substr((string) $debt->date, 0, 10))
    ->concat($linked->map(fn(Expense $e) => Carbon::parse($e->date)->addMonthsNoOverflow($e->next ? 1 : 0)->format("Y-m-d")))
    ->push(Carbon::now()->format("Y-m-d"))
    ->max();
    $rows = collect((new Summary($user))->debtsAsOf(Carbon::parse($latest)->startOfMonth()->format("Y-m-d")))->keyBy(fn($row) => $row["debt"]->id);

    $payments = $linked->groupBy("debt_id");

    return $debts->map(fn(Debt $debt) => $debt->toArray() + [
      "paid" => $rows[$debt->id]["paid"],
      "pending" => $rows[$debt->id]["pending"],
      "payments" => ($payments[$debt->id] ?? collect())->map(fn(Expense $e) => $e->only(["id", "date", "amount", "description", "source_id"]))->values()->all(),
    ])->values()->all();
  }
}
