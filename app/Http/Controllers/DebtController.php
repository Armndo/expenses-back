<?php

namespace App\Http\Controllers;

use App\Models\Debt;
use App\Models\Expense;
use App\Models\Person;
use App\Models\User;
use App\Services\Summary;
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
        || $expense->shares()->exists()
        || ($expense->source->currency !== Summary::baseCurrency() && !$request->has("amount"))) {
        return response()->json("error", 400);
      }
    }

    $this->readPerson($request, $user);

    $pick = fn(string $key, mixed $fromExpense) => $request->has($key) ? $request->input($key) : $fromExpense;
    $data = [
      "person" => $request->input("person"),
      "amount" => $pick("amount", $expense?->amount),
      "parts" => $request->input("parts"),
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

    $this->readPerson($request, $user);
    $data = [];

    foreach (["person", "amount", "parts", "currency", "date", "description"] as $key) {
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

  /** A debt with something paid stays: its payments are unlinked or deleted first, so none is left without saying what it paid. */
  public function destroy($debt_id) {
    $user = User::find(Auth::user()->id);
    $debt = $user->debts()->find($debt_id);

    if (!$debt || $debt->payments()->exists()) {
      return response()->json("error", 400);
    }

    try {
      $debt->delete();
    } catch (Exception $e) {
      return response()->json("error", 400);
    }
  }

  /** `person_id`, when sent, says who it is instead of `person`. */
  private function readPerson(Request $request, User $user): void {
    if ($request->input("person_id") !== null) {
      $request->merge(["person" => Person::meant($user, $request->input("person_id"), $request->input("person"))]);
    }
  }

  /**
   * A person, an amount above zero, parts that are a whole number or nothing, a real date, a description that is text or nothing and pesos (the only currency of a debt for now).
   */
  private function valid(array $data): bool {
    $person = $data["person"];
    $date = $data["date"];

    return is_string($person) && trim($person) !== "" && mb_strlen($person) <= 255
      && is_numeric($data["amount"]) && (float) $data["amount"] > 0
      && ($data["parts"] === null || filter_var($data["parts"], FILTER_VALIDATE_INT, ["options" => ["min_range" => 1, "max_range" => 600]]) !== false)
      && $data["currency"] === Summary::baseCurrency()
      && is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $p) === 1 && checkdate((int) $p[2], (int) $p[3], (int) $p[1])
      && ($data["description"] === null || is_string($data["description"]));
  }

  /** One debt as `present()` gives it. */
  private function find(User $user, int $id): array {
    return collect($this->present($user))->firstWhere("id", $id);
  }

  private function present(User $user): array {
    return (new Summary($user))->allDebts();
  }
}
