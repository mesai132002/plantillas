<?php
namespace Database\Seeders;
use Illuminate\Database\Seeder;
use App\Models\{User,Role,Permission,Department,JobPosition,Employee,EmploymentRelationship,AttendanceCode,PayrollPeriod,PayrollConcept};
class DatabaseSeeder extends Seeder {
 public function run():void {
  $perms=['hr.read','hr.write','attendance.read','attendance.import','payroll.create','payroll.calculate','payroll.submit','payroll.approve','payroll.lock','treasury.dispersion','cfdi.issue','accounting.post'];
  foreach($perms as $p) Permission::firstOrCreate(['code'=>$p],['description'=>$p]);
  $role=Role::firstOrCreate(['code'=>'system_admin'],['name'=>'Administrador técnico','description'=>'Administración de plataforma; no implica aprobación financiera.']);
  $role->permissions()->sync(Permission::whereIn('code',$perms)->pluck('id'));
  if(app()->environment('local')){
   $u=User::firstOrCreate(['email'=>'admin.sing@example.test'],['name'=>'Administrador Demo','password'=>'ChangeMe-Local-Only!','active'=>true]);$u->roles()->syncWithoutDetaching([$role->id]);
  }
  foreach([[1,'A','Asistió'],[2,'F','Falta'],[3,'I','Incapacidad'],[4,'C','Comisión'],[5,'P','Pendiente'],[6,'DF','Día festivo'],[7,'B','Ya no está en departamento'],[8,'D','Descanso 6° y 7° Día'],[9,'V','Vacaciones'],[10,'R','Retardo'],[11,'DE','Día económico']] as [$code,$key,$label])
   AttendanceCode::firstOrCreate(['code'=>$code],['short_key'=>$key,'label'=>$label,'payroll_effect'=>'review_only','active'=>true]);
  $dep=Department::firstOrCreate(['code'=>'DEMO-RH'],['name'=>'Departamento Demo','active'=>true]);
  $pos=JobPosition::firstOrCreate(['code'=>'DEMO-AUX'],['name'=>'Puesto Demo','department_id'=>$dep->id,'active'=>true]);
  $emp=Employee::firstOrCreate(['employee_no'=>'SYN-0001'],['first_name'=>'PERSONA','last_name'=>'SINTETICA','active'=>true]);
  EmploymentRelationship::firstOrCreate(['employee_id'=>$emp->id,'start_date'=>'2026-01-01'],['department_id'=>$dep->id,'job_position_id'=>$pos->id,'labor_regime'=>'base','union_status'=>'not_applicable','appointment_type'=>'definitive','social_security_scheme'=>'to_be_verified','monthly_base_salary'=>18000,'monthly_compensation'=>2000,'currency'=>'MXN','status'=>'active']);
  PayrollPeriod::firstOrCreate(['code'=>'DEMO-2026-12-Q1'],['starts_on'=>'2026-12-01','ends_on'=>'2026-12-15','frequency'=>'biweekly','status'=>'open']);
  PayrollConcept::firstOrCreate(['code'=>'PER-BASE','effective_from'=>'2026-01-01'],['name'=>'Percepción base demo','kind'=>'perception','calculation_method'=>'fixed','value'=>10000,'taxable'=>true,'active'=>true]);
  PayrollConcept::firstOrCreate(['code'=>'DED-DEMO','effective_from'=>'2026-01-01'],['name'=>'Deducción demostrativa','kind'=>'deduction','calculation_method'=>'fixed','value'=>500,'taxable'=>false,'active'=>true]);
 }
}
