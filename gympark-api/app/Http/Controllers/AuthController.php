<?php

namespace App\Http\Controllers;

use App\Services\AuthService;
use App\Support\Input;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    public function __construct(private AuthService $auth) {}

    public function login(Request $request)
    {
        $input = Input::json($request);
        $email = $input->string('Email', required: true, max: 254);
        $password = $input->string('Password', required: true, max: 128);
        $input->check();
        [$user, $cookie] = $this->auth->login($email, $password);

        return response()->json($user)->withCookie($cookie);
    }

    public function me(Request $request)
    {
        return response()->json(AuthService::userDto($this->auth->current($this->account($request)->Id)));
    }

    public function changePassword(Request $request)
    {
        $input = Input::json($request);
        $current = $input->string('CurrentPassword', required: true, max: 128);
        $new = $input->string('NewPassword', required: true, min: 12, max: 128);
        $confirm = $input->string('ConfirmPassword', required: true);
        $input->check();
        [$user, $cookie] = $this->auth->change($this->account($request)->Id, $current, $new, $confirm);

        return response()->json($user)->withCookie($cookie);
    }

    public function logout(Request $request)
    {
        $this->auth->logout($this->account($request)->SessionId);

        return response()->noContent()->withCookie($this->auth->cookie('', 1));
    }
}
