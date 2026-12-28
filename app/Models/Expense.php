<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Expense extends Model
{
  use HasFactory;

  protected $dateFormat = "Y-m-d H:i:sO";

  protected $fillable = [
    "amount",
    "description",
    "date",
    "next",
    "instalments",
    "recurs_every",
    "ends_on",
    "category_id",
    "source_id",
    "debt_id",
  ];

  protected $hidden = [
    "created_at",
    "updated_at",
    "source_id",
  ];

  protected $casts = [
    "amount" => "float",
    "next" => "boolean",
  ];

  public $timestamps = true;

  public function source() {
    return $this->belongsTo(Source::class);
  }

  public function category() {
    return $this->belongsTo(Category::class);
  }

  /** The parts of other people in this expense: they owe them to the user. */
  public function shares() {
    return $this->hasMany(Debt::class)->where("direction", "lent")->orderBy("id");
  }

  /** `shares` as the clients read it. */
  public function withShares(): self {
    $shares = $this->shares()->get()->map(fn(Debt $share) => $share->only(["person", "person_id", "amount"]))->all();
    $this->unsetRelation("shares");

    return $this->setAttribute("shares", $shares);
  }

  /** The debt this expense pays, if any. */
  public function debt() {
    return $this->belongsTo(Debt::class);
  }
}
