<?php

namespace App\Http\Controllers\Concerns;

use App\Models\User;

trait ChecksCategories
{
  /** No category (`null`), the one the record already has, or one of the user's that is not disabled. */
  private function categoryAllowed(User $user, mixed $id, mixed $current): bool {
    if ($id === null || $id == $current) {
      return true;
    }

    return $user->categories()->where("id", $id)->where("disabled", false)->exists();
  }
}
