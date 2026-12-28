<?php

namespace App\Http\Controllers;

use App\Models\Collection;
use App\Models\Person;
use App\Models\User;
use App\Services\Summary;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Collecting what is owed to the user: one record per deposit. With `debt_id` it pays that record, else what the person
 * (`person_id` or `person`) owes, oldest first; only what is dated up to the collection. What is over is saved as an income of the same account, with the `skip_budget` that is sent.
 */
class CollectionController extends Controller
{
  public function store(Request $request) {
    return $this->save($request, User::find(Auth::user()->id), null);
  }

  public function update(Request $request, $collection_id) {
    $user = User::find(Auth::user()->id);
    $collection = $user->collections()->find($collection_id);

    return $collection ? $this->save($request, $user, $collection) : response()->json("error", 400);
  }

  public function destroy($collection_id) {
    $user = User::find(Auth::user()->id);
    $collection = $user->collections()->find($collection_id);

    if (!$collection) {
      return response()->json("error", 400);
    }

    DB::transaction(function () use ($collection) {
      $income = $collection->income;
      $collection->delete();
      $income?->delete();
    });
  }

  /**
   * An update is the whole deposit again: what it does not send stays. It is applied anew only when the amount, the date
   * or who pays change.
   */
  private function save(Request $request, User $user, ?Collection $current) {
    $received = $request->has("amount") ? $request->input("amount")
      : ($current ? round($current->amount + ($current->income?->amount ?? 0), 2) : null);
    $date = substr((string) $request->input("date", $current?->date), 0, 10);
    $description = $request->has("description") ? $request->input("description") : $current?->description;
    $source = $user->sources()->find((int) $request->input("source_id", $current?->source_id));

    // Who pays: a record, or a person. Sending either one replaces what there was.
    $named = $request->input("debt_id") !== null || $request->input("person_id") !== null || $request->input("person") !== null;
    $debtId = $named ? $request->input("debt_id") : $current?->debt_id;
    $record = $debtId === null ? null : $user->lent()->find((int) $debtId);

    if ($record) {
      $person = $record->contact;
    } elseif (!$named) {
      $person = $current?->contact;
    } else {
      $name = Person::meant($user, $request->input("person_id"), $request->input("person"));
      $person = is_string($name) ? $user->people()->whereRaw("lower(name) = lower(?)", [trim($name)])->first() : null;
    }

    if (!$person || ($debtId !== null && !$record) || !$source || $source->currency !== Summary::baseCurrency()
      || ($source->disabled && $source->id !== $current?->source_id)
      || !is_numeric($received) || (float) $received <= 0
      || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $p) !== 1 || !checkdate((int) $p[2], (int) $p[3], (int) $p[1])
      || ($description !== null && !is_string($description))
      || ($request->has("skip_budget") && filter_var($request->skip_budget, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === null)) {
      return response()->json("error", 400);
    }

    // Only of what is over; without it, the income keeps what it had.
    $skip = $request->has("skip_budget") ? $request->boolean("skip_budget") : null;

    $anew = !$current || $date !== substr((string) $current->date, 0, 10) || $person->id !== $current->person_id
      || $record?->id !== $current->debt_id
      || round((float) $received, 2) !== round($current->amount + ($current->income?->amount ?? 0), 2);

    try {
      $collection = DB::transaction(function () use ($user, $current, $anew, $record, $person, $source, $received, $date, $description, $skip) {
        $oldIncome = $current?->income;
        // The words its income was given, to tell whether the user changed them.
        $oldWords = $current ? ($current->description ?? "PAGO {$current->contact->name}") : null;

        $items = [];

        if ($anew) {
          // What it paid before is open again.
          $current?->items()->delete();
          $records = $record ? collect([$record]) : $user->lent()->where("person_id", $person->id)->orderBy("date")->orderBy("id")->get();
          $left = round((float) $received, 2);

          foreach ($records->filter(fn($debt) => substr((string) $debt->date, 0, 10) <= $date) as $debt) {
            $take = min($left, $debt->left());

            if ($take >= 0.005) {
              $items[] = ["debt_id" => $debt->id, "amount" => $take];
              $left = round($left - $take, 2);
            }
          }

          // Nothing owed: it is not a collection.
          if (!$items) {
            throw new Exception("nothing owed");
          }
        } else {
          $left = round((float) $received - $current->amount, 2);
        }

        // An edit keeps the same income, with its `skip_budget` and its description if it was changed.
        $income = null;

        if ($left >= 0.005) {
          $words = $description ?? "PAGO {$person->name}";
          $income = $oldIncome ?? $source->incomes()->make();
          $income->fill([
            "source_id" => $source->id, "date" => $date, "amount" => $left,
            "description" => $oldIncome && $oldIncome->description !== $oldWords ? $oldIncome->description : $words,
          ] + ($skip === null ? [] : ["skip_budget" => $skip]))->save();
        }

        $collection = $current ?? new Collection();
        $collection->fill([
          "user_id" => $user->id, "person_id" => $person->id, "debt_id" => $record?->id, "source_id" => $source->id,
          "income_id" => $income?->id, "amount" => round((float) $received - $left, 2), "date" => $date, "description" => $description,
        ])->save();
        $collection->items()->createMany($items);
        // Nothing is over any more.
        if (!$income) {
          $oldIncome?->delete();
        }

        return $collection;
      });
    } catch (Exception $e) {
      return response()->json("error", 400);
    }

    $collection = $collection->fresh(["items", "income", "contact"]);
    $excess = $collection->income?->amount ?? 0;

    return response()->json([
      "id" => $collection->id, "person" => $collection->contact->name, "person_id" => $collection->person_id,
      "source_id" => $collection->source_id, "date" => $collection->date, "description" => $collection->description,
      "amount" => $collection->amount, "excess" => $excess,
      "items" => $collection->items->map(fn($item) => $item->only(["debt_id", "amount"]))->all(),
    ], $current ? 200 : 201);
  }
}
