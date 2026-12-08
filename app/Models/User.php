<?php
namespace App\Models;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
class User extends Authenticatable {
 use HasApiTokens, Notifiable;
 protected $fillable=['name','email','password','active'];
 protected $hidden=['password','remember_token'];
 protected function casts(): array { return ['password'=>'hashed','active'=>'boolean','email_verified_at'=>'datetime']; }
 public function roles(): BelongsToMany { return $this->belongsToMany(Role::class); }
 public function hasPermission(string $permission): bool {
  return $this->active && $this->roles()->whereHas('permissions',fn($q)=>$q->where('code',$permission))->exists();
 }
}
