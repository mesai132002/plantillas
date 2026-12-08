<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\{User,Role,Permission,Employee,AttendanceCode,AttendanceRecord,Department,PayrollPeriod,PayrollConcept,PayrollRun,EmploymentRelationship};
class SingApiTest extends TestCase {
 use RefreshDatabase;
 private function userWith(array $permissions):User {
  $u=User::create(['name'=>'Tester','email'=>'tester@example.test','password'=>'password','active'=>true]);
  $r=Role::create(['name'=>'Tester','code'=>'tester']);
  foreach($permissions as $p){$perm=Permission::create(['code'=>$p]);$r->permissions()->attach($perm);}
  $u->roles()->attach($r);return $u;
 }
 public function test_attendance_import_is_idempotent_and_hr_wins():void {
  $u=$this->userWith(['attendance.import','attendance.read']);
  $d=Department::create(['code'=>'D1','name'=>'Demo','active'=>true]);
  $e=Employee::create(['employee_no'=>'SYN-100','first_name'=>'ANA','last_name'=>'PRUEBA','active'=>true]);
  foreach([[1,'A','Asistió'],[2,'F','Falta']] as [$c,$k,$l])AttendanceCode::create(['code'=>$c,'short_key'=>$k,'label'=>$l,'active'=>true]);
  $row=['employee_no'=>'SYN-100','date'=>'2026-12-01','code'=>2,'source'=>'department','source_key'=>'dep-1','department_id'=>$d->id];
  $this->actingAs($u)->postJson('/api/attendance/import',['rows'=>[$row]])->assertOk()->assertJsonPath('inserted',1);
  $this->actingAs($u)->postJson('/api/attendance/import',['rows'=>[$row]])->assertOk()->assertJsonPath('duplicates',1);
  $row['code']=1;$row['source']='hr';$row['source_key']='rh-1';
  $this->actingAs($u)->postJson('/api/attendance/import',['rows'=>[$row]])->assertOk()->assertJsonPath('conflicts',1);
  $this->assertDatabaseHas('attendance_records',['employee_id'=>$e->id,'source'=>'hr','source_key'=>'rh-1']);
 }
 public function test_user_without_permission_is_forbidden():void {
  $u=$this->userWith([]);
  $this->actingAs($u)->getJson('/api/employees')->assertForbidden();
 }
 public function test_payroll_engine_calculates_decimal_totals():void {
  $u=$this->userWith(['payroll.create','payroll.calculate']);
  $d=Department::create(['code'=>'D2','name'=>'Demo','active'=>true]);
  $e=Employee::create(['employee_no'=>'SYN-200','first_name'=>'LUIS','last_name'=>'DEMO','active'=>true]);
  $rel=EmploymentRelationship::create(['employee_id'=>$e->id,'department_id'=>$d->id,'labor_regime'=>'base','appointment_type'=>'definitive','start_date'=>'2026-01-01','monthly_base_salary'=>20000,'monthly_compensation'=>0,'status'=>'active','currency'=>'MXN']);
  $period=PayrollPeriod::create(['code'=>'P1','starts_on'=>'2026-12-01','ends_on'=>'2026-12-15','frequency'=>'biweekly','status'=>'open']);
  PayrollConcept::create(['code'=>'P','name'=>'Percepción','kind'=>'perception','calculation_method'=>'fixed','value'=>10000,'effective_from'=>'2026-01-01','active'=>true]);
  PayrollConcept::create(['code'=>'D','name'=>'Deducción','kind'=>'deduction','calculation_method'=>'fixed','value'=>500,'effective_from'=>'2026-01-01','active'=>true]);
  $run=PayrollRun::create(['payroll_period_id'=>$period->id,'run_no'=>'R1','status'=>'draft','created_by'=>$u->id]);
  $this->actingAs($u)->postJson("/api/payroll/runs/{$run->id}/calculate")->assertOk();
  $this->assertDatabaseHas('payroll_items',['payroll_run_id'=>$run->id,'employee_id'=>$e->id,'gross_total'=>'10000.00','deduction_total'=>'500.00','net_total'=>'9500.00']);
 }
}
