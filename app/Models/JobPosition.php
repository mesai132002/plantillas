<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class JobPosition extends Model { protected $fillable=['code','name','department_id','budget_key','active']; protected function casts(): array{return ['active'=>'boolean'];} }
