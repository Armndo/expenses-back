<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Someone the user has debts with. The names are unique per user, however they are capitalized. */
class Person extends Model
{
  protected $dateFormat = "Y-m-d H:i:sO";

  protected $fillable = ["name"];

  protected $visible = ["id", "name"];

  public function user() {
    return $this->belongsTo(User::class);
  }

  public function debts() {
    return $this->hasMany(Debt::class);
  }

  /**
   * The name a request means: the one of the user's person in `person_id` when it is sent (so a client with an old name does not create
   * the person again), else `person` as it is. A `person_id` that is not one of the user's is null, which no validation accepts.
   */
  public static function meant(User $user, mixed $id, mixed $name): mixed {
    if ($id === null) {
      return $name;
    }

    return filter_var($id, FILTER_VALIDATE_INT) === false ? null : $user->people()->find((int) $id)?->name;
  }

  public function collections() {
    return $this->hasMany(Collection::class);
  }

  /** The person of the user with that name, created when there is none. */
  public static function named(User $user, string $name): self {
    $name = trim($name);

    return $user->people()->whereRaw("lower(name) = lower(?)", [$name])->first() ?? $user->people()->create(["name" => $name]);
  }
}
