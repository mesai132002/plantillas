<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class AttendanceCode extends Model { protected $fillable=['code','short_key','label','payroll_effect','active']; protected function casts():array{return ['active'=>'boolean'];} }
