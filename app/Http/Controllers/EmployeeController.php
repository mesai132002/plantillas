<?php
namespace App\Http\Controllers;
use App\Models\{Employee,EmploymentRelationship};
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
class EmployeeController {
 public function index(){return Employee::with(['relationships'=>fn($q)=>$q->latest('start_date')])->where('active',true)->paginate(30);}
 public function store(Request $r, AuditLogger $audit){
  $d=$r->validate(['employee_no'=>'required|string|max:40|unique:employees,employee_no','first_name'=>'required|string|max:100','last_name'=>'required|string|max:150','curp_hash'=>'nullable|string|max:128']);
  $e=Employee::create($d+['active'=>true]);$audit->record('employee.created','employee',$e->id,['employee_no'=>$e->employee_no]);return response()->json($e,201);
 }
 public function relationship(Request $r, Employee $employee, AuditLogger $audit){
  $d=$r->validate(['department_id'=>'required|exists:departments,id','job_position_id'=>'nullable|exists:job_positions,id',
   'labor_regime'=>'required|in:base,trust,temporary,honorarios,other','union_status'=>'nullable|in:unionized,non_unionized,not_applicable',
   'appointment_type'=>'required|string|max:40','social_security_scheme'=>'nullable|string|max:40','start_date'=>'required|date',
   'end_date'=>'nullable|date|after_or_equal:start_date','monthly_base_salary'=>'required|numeric|min:0',
   'monthly_compensation'=>'required|numeric|min:0','source_document'=>'nullable|string|max:180']);
  return DB::transaction(function()use($employee,$d,$audit){
   $rel=EmploymentRelationship::create($d+['employee_id'=>$employee->id,'status'=>'active','currency'=>'MXN']);
   $audit->record('employment_relationship.created','employment_relationship',$rel->id,['employee_id'=>$employee->id,'department_id'=>$rel->department_id]);
   return response()->json($rel,201);
  });
 }
}
