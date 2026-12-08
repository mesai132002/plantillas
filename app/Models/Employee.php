<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
class Employee extends Model {
 protected $fillable=['employee_no','first_name','last_name','curp_hash','rfc_encrypted','active'];
 protected $hidden=['curp_hash','rfc_encrypted'];
 protected function casts(): array{return ['active'=>'boolean','rfc_encrypted'=>'encrypted'];}
 public function relationships(): HasMany{return $this->hasMany(EmploymentRelationship::class);}
}
