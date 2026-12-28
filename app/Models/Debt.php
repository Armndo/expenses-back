<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * What the user owes to a person for a purchase that person paid for them. It is not an expense: it counts as spending only through the
 * expenses that pay it (`payments`), when they are paid, and what is left (`pending`) is subtracted from the running balance.
 */
class Debt extends Model
{
  use HasFactory;

  protected $dateFormat = "Y-m-d H:i:sO";

  protected $fillable = [
    "direction",
    "expense_id",
    "source_id",
    "category_id",
    "person",
    "amount",
    "parts",
    "currency",
    "date",
    "description",
  ];

  protected $hidden = [
    "created_at",
    "updated_at",
    "user_id",
    "contact",
    // Of the records owed to the user; a debt has none of them.
    "direction",
    "expense_id",
    "source_id",
    "category_id",
    "forgiven",
    "forgiven_on",
    "items",
    "expense",
  ];

  /** The clients send and read the person by name; `person_id` is worked out when saving. */
  protected $appends = ["person"];

  protected $with = ["contact"];

  private ?string $newPerson = null;

  protected $casts = [
    "amount" => "float",
    "parts" => "integer",
    "forgiven" => "float",
  ];

  public $timestamps = true;

  protected static function booted(): void {
    static::saving(function (Debt $debt) {
      if ($debt->newPerson !== null) {
        $debt->person_id = Person::named($debt->user()->first(), $debt->newPerson)->id;
      }
    });

    static::saved(function (Debt $debt) {
      $debt->newPerson = null;
      $debt->unsetRelation("contact");
    });
  }

  public function getPersonAttribute(): ?string {
    return $this->newPerson ?? $this->contact?->name;
  }

  public function setPersonAttribute(string $name): void {
    $this->newPerson = $name;
  }

  public function contact() {
    return $this->belongsTo(Person::class, "person_id");
  }

  public function user() {
    return $this->belongsTo(User::class);
  }

  /** The expense it is a part of, when it is one. */
  public function expense() {
    return $this->belongsTo(Expense::class);
  }

  /** What has been collected of it, when it is owed to the user. */
  public function items() {
    return $this->hasMany(CollectionItem::class);
  }

  public function collected(): float {
    return round((float) $this->items()->sum("amount"), 2);
  }

  /** What is still to be collected, counting every collection and what was forgiven. */
  public function left(): float {
    return round(max(0.0, $this->amount - $this->collected() - ($this->forgiven ?? 0.0)), 2);
  }

  /** The expenses that pay it. */
  public function payments() {
    return $this->hasMany(Expense::class);
  }
}
