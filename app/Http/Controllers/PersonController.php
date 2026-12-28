<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The people of the debts. They are created by saving a debt with a new name; here they are renamed, merged and, when nothing uses
 * them, deleted. The errors are a 400 with the body `"error"`, as in the other controllers.
 */
class PersonController extends Controller
{
  public function update(Request $request, $person_id) {
    $user = User::find(Auth::user()->id);
    $person = $user->people()->find($person_id);
    $name = $request->input("name");

    if (!$person || !is_string($name) || trim($name) === "" || mb_strlen(trim($name)) > 255
      // Another person with that name: they are merged, not renamed.
      || $user->people()->where("id", "!=", $person->id)->whereRaw("lower(name) = lower(?)", [trim($name)])->exists()) {
      return response()->json("error", 400);
    }

    $person->update(["name" => trim($name)]);

    return response()->json($person);
  }

  /** Gives the debts of the person to the one in `into` and deletes it. */
  public function merge(Request $request, $person_id) {
    $user = User::find(Auth::user()->id);
    $person = $user->people()->find($person_id);
    $into = $user->people()->find($request->integer("into"));

    if (!$person || !$into || $person->id === $into->id) {
      return response()->json("error", 400);
    }

    DB::transaction(function () use ($person, $into) {
      // Two parts of the same expense become one.
      foreach ($person->debts()->whereNotNull("expense_id")->get() as $share) {
        if ($other = $into->debts()->where("expense_id", $share->expense_id)->first()) {
          $forgiven = round(($other->forgiven ?? 0) + ($share->forgiven ?? 0), 2);
          $other->forceFill([
            "amount" => $other->amount + $share->amount,
            "forgiven" => $forgiven > 0 ? $forgiven : null,
            // Of two dates the later one: before it, part of this was still owed.
            "forgiven_on" => max($other->forgiven_on, $share->forgiven_on),
          ])->save();
          $share->items()->update(["debt_id" => $other->id]);
          $person->collections()->where("debt_id", $share->id)->update(["debt_id" => $other->id]);
          $share->delete();
        }
      }

      $person->debts()->update(["person_id" => $into->id]);
      $person->collections()->update(["person_id" => $into->id]);
      $person->delete();
    });

    return response()->json($into);
  }

  public function destroy($person_id) {
    $user = User::find(Auth::user()->id);
    $person = $user->people()->find($person_id);

    if (!$person || $person->debts()->exists() || $person->collections()->exists()) {
      return response()->json("error", 400);
    }

    $person->delete();
  }
}
