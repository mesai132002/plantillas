<?php
namespace App\Services;
use App\Models\{Employee,AttendanceCode,AttendanceRecord};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
class AttendanceImportService {
 public function import(array $rows, int $userId): array {
  $inserted=0; $duplicates=0; $conflicts=0;
  DB::transaction(function() use($rows,$userId,&$inserted,&$duplicates,&$conflicts) {
   foreach($rows as $row) {
    $employee=Employee::where('employee_no',$row['employee_no'])->first();
    if(!$employee) throw ValidationException::withMessages(['employee_no'=>"Empleado no encontrado: {$row['employee_no']}"]);
    $code=AttendanceCode::where('code',(int)$row['code'])->firstOrFail();
    $source=$row['source'] ?? 'department';
    if(!in_array($source,['department','hr'],true)) throw ValidationException::withMessages(['source'=>'Origen inválido.']);
    $sourceKey=$row['source_key'] ?? hash('sha256',implode('|',[$employee->id,$row['date'],$code->id,$source]));
    if(AttendanceRecord::where('source_key',$sourceKey)->exists()){ $duplicates++; continue; }
    $existing=AttendanceRecord::where('employee_id',$employee->id)->whereDate('attendance_date',$row['date'])->first();
    if($existing && $existing->source==='hr' && $source==='department'){ $duplicates++; continue; }
    if($existing && $existing->source==='department' && $source==='hr'){
      $existing->update(['attendance_code_id'=>$code->id,'source'=>'hr','source_key'=>$sourceKey,
       'department_id'=>$row['department_id'] ?? $existing->department_id,'captured_by'=>$userId,
       'arrival_time'=>$row['arrival_time'] ?? null,'notes'=>$row['notes'] ?? null,
       'raw_payload'=>['superseded_record_id'=>$existing->id]]);
      $conflicts++; $inserted++; continue;
    }
    AttendanceRecord::create(['employee_id'=>$employee->id,'attendance_date'=>$row['date'],'attendance_code_id'=>$code->id,
      'source'=>$source,'source_key'=>$sourceKey,'department_id'=>$row['department_id'] ?? null,'captured_by'=>$userId,
      'arrival_time'=>$row['arrival_time'] ?? null,'notes'=>$row['notes'] ?? null,'raw_payload'=>$row]);
    $inserted++;
   }
  });
  return compact('inserted','duplicates','conflicts');
 }
}
