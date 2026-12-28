<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ChecksCategories;
use App\Models\Expense;
use App\Models\Debt;
use App\Models\Person;
use App\Models\User;
use App\Services\Summary;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Money lent: a `lent` record with no expense. With `source_id` the money left that account or card and counts as spent; without it
 * (`Already lent`) it only writes down what was already owed. The parts of others in an expense are managed with the expense.
 * The errors are a 400 with the body `"error"`, as in the other controllers.
 */
class LentController extends Controller
{
  use ChecksCategories;

  /**
   * Creates a loan. With `from_expense_id` it converts an expense of the user into it: the loan takes the account, amount, date, category and
   * description of the expense (anything the request sends instead wins) and the expense is deleted, in one transaction. A loan leaves its
   * account and counts in `spent` like an expense, so nothing else changes. Only a plain expense, not a refund, not billed next period (a loan
   * has no `next`), not shared and not one that pays a debt can be converted.
   */
  public function store(Request $request) {
    $user = User::find(Auth::user()->id);

    if (!$request->filled("from_expense_id")) {
      return $this->save($request, $user, null);
    }

    $expense = Expense::query()
    ->whereHas("source", fn($query) => $query->where("user_id", $user->id))
    ->find($request->input("from_expense_id"));

    if (!$expense || $expense->instalments !== null || $expense->recurs_every !== null || $expense->debt_id !== null || $expense->next
      || $expense->amount <= 0 || $expense->shares()->exists()) {
      return response()->json("error", 400);
    }

    return $this->save($request, $user, null, $expense);
  }

  public function update(Request $request, $lent_id) {
    $user = User::find(Auth::user()->id);
    $loan = $user->lent()->whereNull("expense_id")->find($lent_id);

    return $loan ? $this->save($request, $user, $loan) : response()->json("error", 400);
  }

  public function destroy($lent_id) {
    $user = User::find(Auth::user()->id);
    $loan = $user->lent()->whereNull("expense_id")->find($lent_id);

    // With something collected, the collection goes first.
    if (!$loan || $loan->items()->exists()) {
      return response()->json("error", 400);
    }

    $loan->delete();
  }

  /** Gives up what is left of a loan or of a part of an expense, from `date` on (today by default). No money moves. */
  public function forgive(Request $request, $lent_id) {
    $record = User::find(Auth::user()->id)->lent()->find($lent_id);
    $date = $request->input("date", now()->toDateString());

    if (!$record || $record->forgiven !== null || $record->left() < 0.005
      || !is_string($date) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $p) !== 1 || !checkdate((int) $p[2], (int) $p[3], (int) $p[1])) {
      return response()->json("error", 400);
    }

    $record->forceFill(["forgiven" => $record->left(), "forgiven_on" => $date])->save();

    return response()->json(["id" => $record->id, "forgiven" => $record->forgiven, "forgiven_on" => $date]);
  }

  public function unforgive($lent_id) {
    $record = User::find(Auth::user()->id)->lent()->find($lent_id);

    if (!$record || $record->forgiven === null) {
      return response()->json("error", 400);
    }

    $record->forceFill(["forgiven" => null, "forgiven_on" => null])->save();
  }

  private function save(Request $request, User $user, ?Debt $loan, ?Expense $expense = null) {
    // What the request does not send stays as the loan has it, or comes from the expense that is converted.
    $from = $loan ?? $expense;
    $value = fn(string $key) => $request->has($key) ? $request->input($key) : $from?->{$key};
    $person = $request->input("person_id") !== null
      ? Person::meant($user, $request->input("person_id"), null)
      : $value("person");
    $amount = $value("amount");
    $date = substr((string) $value("date"), 0, 10);
    $parts = $value("parts");
    $description = $value("description");
    $category = $value("category_id");
    $sourceId = $value("source_id");
    $source = $sourceId === null ? null : $user->sources()->find((int) $sourceId);

    if (!is_string($person) || trim($person) === "" || mb_strlen($person) > 255
      // With something collected it stays with who paid it.
      || ($loan && mb_strtolower(trim($person)) !== mb_strtolower($loan->contact->name) && $loan->items()->exists())
      // Nor past a collection that pays it: a collection only pays what is dated up to it.
      || ($loan && $date !== substr((string) $loan->date, 0, 10) && $loan->items()->whereHas("collection", fn($query) => $query->where("date", "<", $date))->exists())
      || !is_numeric($amount) || (float) $amount <= 0 || ($loan && round((float) $amount, 2) < $loan->collected())
      || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $p) !== 1 || !checkdate((int) $p[2], (int) $p[3], (int) $p[1])
      || ($parts !== null && filter_var($parts, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1, "max_range" => 600]]) === false)
      || ($description !== null && !is_string($description))
      // The account: the user's, in pesos, and not a disabled one unless it is where the loan already was.
      || ($sourceId !== null && (!$source || $source->currency !== Summary::baseCurrency() || ($source->disabled && $source->id !== $from?->source_id)))
      // A category is for what counts as spent, which what has no account never does.
      || ($category !== null && ($source === null || !$this->categoryAllowed($user, $category, $from?->category_id)))) {
      return response()->json("error", 400);
    }

    $created = $loan === null;
    $loan ??= new Debt();

    try {
      $loan->forceFill(["user_id" => $user->id, "direction" => "lent", "amount" => $amount, "parts" => $parts, "date" => $date,
        "description" => $description, "source_id" => $source?->id, "category_id" => $category, "currency" => Summary::baseCurrency()]);
      $loan->person = $person;
      DB::transaction(function () use ($loan, $expense) {
        $loan->save();
        $expense?->delete();
      });
    } catch (Exception $e) {
      return response()->json("error", 400);
    }

    return response()->json($loan->only(["id", "person", "person_id", "amount", "parts", "date", "description", "source_id", "category_id"]), $created ? 201 : 200);
  }
}
