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
    "person",
    "amount",
    "currency",
    "date",
    "description",
    "category_id",
  ];

  protected $hidden = [
    "created_at",
    "updated_at",
    "user_id",
  ];

  protected $casts = [
    "amount" => "float",
  ];

  public $timestamps = true;

  public function user() {
    return $this->belongsTo(User::class);
  }

  public function category() {
    return $this->belongsTo(Category::class);
  }

  /** The expenses that pay it. */
  public function payments() {
    return $this->hasMany(Expense::class);
  }
}
