<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class EmploymentRelationship extends Model { public function employee(){return $this->belongsTo(Employee::class);}
 protected $fillable=['employee_id','department_id','job_position_id','labor_regime','union_status','appointment_type','social_security_scheme','start_date','end_date','monthly_base_salary','monthly_compensation','currency','status','source_document'];
 protected function casts(): array{return ['start_date'=>'date','end_date'=>'date','monthly_base_salary'=>'decimal:2','monthly_compensation'=>'decimal:2'];}
}
