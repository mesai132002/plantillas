<?php
namespace App\Http\Controllers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use App\Models\User;
class AuthController {
 public function login(Request $request) {
  $data=$request->validate(['email'=>'required|email','password'=>'required|string']);
  $user=User::where('email',$data['email'])->where('active',true)->first();
  if(!$user || !Hash::check($data['password'],$user->password)) return response()->json(['message'=>'Credenciales inválidas.'],422);
  return response()->json(['token'=>$user->createToken('sing-api')->plainTextToken,'user'=>$user->only('id','name','email')]);
 }
 public function me(Request $request){return response()->json($request->user()->load('roles.permissions'));}
 public function logout(Request $request){$request->user()->currentAccessToken()?->delete();return response()->noContent();}
}
