<?php

namespace App\Http\Controllers;

use App\Services\MemberDataService;
use App\Support\Input;
use Illuminate\Http\Request;

/** /api/me: the member's own data. */
class MemberController extends Controller
{
    public function __construct(private MemberDataService $data) {}

    public function show(Request $request)
    {
        return response()->json($this->data->details($this->account($request)->MemberId, false));
    }

    public function profile(Request $request)
    {
        $input = Input::json($request);
        $first = $input->string('FirstName', max: 100);
        $last = $input->string('LastName', max: 100);
        $phone = $input->string('Phone', max: 40);
        $input->check();

        return response()->json($this->data->profile($this->account($request)->MemberId, $first, $last, $phone));
    }
}
