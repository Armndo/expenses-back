<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Source extends Model
{
  use HasFactory;

  protected $dateFormat = "Y-m-d H:i:sO";

  protected $fillable = [
    "name",
    "cutoff",
    "currency",
  ];

  protected $hidden = [
    "user_id",
    "created_at",
    "updated_at",
  ];

  protected $appends = [
    "kind",
  ];

  protected $casts = [
    "disabled" => "boolean",
  ];

  public function user() {
    return $this->belongsTo(User::class);
  }

  public function expenses() {
    return $this->hasMany(Expense::class);
  }

  public function incomes() {
    return $this->hasMany(Income::class);
  }

  /** The money lent out of it. */
  public function loans() {
    return $this->hasMany(Debt::class)->where("direction", "lent");
  }

  /** The deposits of what was owed to the user. */
  public function collections() {
    return $this->hasMany(Collection::class);
  }

  public function outgoingTransfers() {
    return $this->hasMany(Transfer::class, "from_source_id");
  }

  public function incomingTransfers() {
    return $this->hasMany(Transfer::class, "to_source_id");
  }

  /** A source with a cutoff (even 0) is a credit card; without one it is a debit account. */
  public function isCard(): bool {
    return $this->cutoff !== null;
  }

  /** Whether any expense, income, transfer (either end), loan or collection points at this source. */
  public function hasMovements(): bool {
    return $this->expenses()->exists() || $this->incomes()->exists() || $this->outgoingTransfers()->exists() || $this->incomingTransfers()->exists()
      || $this->loans()->exists() || $this->collections()->exists();
  }

  /** Whether it holds what is only kept in pesos: loans, collections or expenses with parts of others. */
  public function hasOwed(): bool {
    return $this->loans()->exists() || $this->collections()->exists()
      || Debt::whereIn("expense_id", $this->expenses()->select("id"))->exists();
  }

  public function getKindAttribute(): string {
    return $this->isCard() ? "card" : "account";
  }
}
