<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class AttendanceRecord extends Model { public function employee(){return $this->belongsTo(Employee::class);} public function attendanceCode(){return $this->belongsTo(AttendanceCode::class);} protected $fillable=['employee_id','attendance_date','attendance_code_id','source','source_key','department_id','captured_by','arrival_time','notes','approved_at','approved_by','raw_payload']; protected function casts():array{return ['attendance_date'=>'date','approved_at'=>'datetime','raw_payload'=>'array'];} }
