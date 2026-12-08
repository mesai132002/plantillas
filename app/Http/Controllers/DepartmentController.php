<?php
namespace App\Http\Controllers;
use App\Models\Department;
use Illuminate\Http\Request;
class DepartmentController {
 public function index(){return Department::where('active',true)->orderBy('name')->paginate(50);}
 public function store(Request $r){$d=$r->validate(['code'=>'required|string|max:30|unique:departments,code','name'=>'required|string|max:180','parent_id'=>'nullable|exists:departments,id']);return Department::create($d+['active'=>true]);}
}
