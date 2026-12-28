<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

class User extends Authenticatable implements OAuthenticatable
{
  protected $dateFormat = "Y-m-d H:i:sO";

  /** @use HasFactory<\Database\Factories\UserFactory> */
  use HasFactory, Notifiable, HasApiTokens;

  /**
  * The attributes that are mass assignable.
  *
  * @var list<string>
  */
  protected $fillable = [
    'username',
    'name',
    'lastname',
    'email',
    'password',
  ];

  /**
  * The attributes that should be hidden for serialization.
  *
  * @var list<string>
  */
  protected $hidden = [
    'password',
    'remember_token',
    'created_at',
    'updated_at',
    'email_verified_at',
  ];

  /**
  * Get the attributes that should be cast.
  *
  * @return array<string, string>
  */
  protected function casts(): array
  {
    return [
      'email_verified_at' => 'datetime',
      'password' => 'hashed',
    ];
  }

  public function categories() {
    return $this->hasMany(Category::class);
  }

  /** What is owed to the user. */
  public function lent() {
    return $this->hasMany(Debt::class)->where("direction", "lent");
  }

  public function collections() {
    return $this->hasMany(Collection::class);
  }

  public function people() {
    return $this->hasMany(Person::class);
  }

  /** What the user owes. What is owed to them is in the same table and never comes through here. */
  public function debts() {
    return $this->hasMany(Debt::class)->where("direction", "owe");
  }

  public function sources() {
    return $this->hasMany(Source::class);
  }

  public function exchangeRates() {
    return $this->hasMany(ExchangeRate::class);
  }

  public function setting() {
    return $this->hasOne(Setting::class);
  }
}
