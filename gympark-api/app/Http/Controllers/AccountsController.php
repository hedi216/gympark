<?php

namespace App\Http\Controllers;

use App\Services\AccountService;
use App\Services\CredentialDelivery;
use App\Support\Input;
use Illuminate\Http\Request;

/** /api/members and /api/employees share one implementation; the route provides the role. */
class AccountsController extends Controller
{
    public function __construct(private AccountService $accounts) {}

    private function role(Request $request): string
    {
        return $request->route()->defaults['role'];
    }

    private function profile(Request $request): array
    {
        $input = Input::json($request);
        $values = [
            'email' => $input->string('Email', required: true, max: 254, email: true),
            'firstName' => $input->string('FirstName', max: 100),
            'lastName' => $input->string('LastName', max: 100),
            'phone' => $input->string('Phone', max: 40),
            'username' => $input->string('Username', max: 100),
            'isActive' => $input->bool('IsActive', true),
            'isAdmin' => $input->bool('IsAdmin'),
        ];
        $input->check();

        return $values;
    }

    public function index(Request $request)
    {
        return response()->json($this->accounts->list(
            $this->role($request), $this->queryString($request, 'search'), $this->queryBool($request, 'active'),
            $this->queryInt($request, 'page', 1), $this->queryInt($request, 'pageSize', 20), $this->queryBool($request, 'sanctioned') ?? false,
        ));
    }

    public function suggest(Request $request)
    {
        return response()->json(['username' => $this->accounts->suggest($this->queryString($request, 'firstName'), $this->queryString($request, 'lastName'))]);
    }

    public function show(Request $request, string $id)
    {
        return response()->json(AccountService::dto($this->accounts->find($id, $this->role($request))));
    }

    public function store(Request $request)
    {
        return response()->json($this->accounts->create($this->profile($request), $this->role($request), $this->account($request)->Id));
    }

    public function update(Request $request, string $id)
    {
        return response()->json($this->accounts->edit($id, $this->role($request), $this->profile($request), $this->account($request)->Id));
    }

    public function sendCredentials(Request $request, string $id, CredentialDelivery $delivery)
    {
        $input = Input::json($request);
        $password = $input->string('TemporaryPassword', required: true, max: 128);
        $input->check();

        return response()->json($delivery->send($id, $this->role($request), $password, $this->account($request)->Id));
    }

    public function changePassword(Request $request, string $id)
    {
        $input = Input::json($request);
        $password = $input->string('NewPassword', required: true, max: 128);
        $input->check();

        return response()->json($this->accounts->changePassword($id, $this->role($request), $password, $this->account($request)->Id));
    }

    public function deactivate(Request $request, string $id)
    {
        return response()->json($this->accounts->setActive($id, $this->role($request), false, $this->account($request)->Id));
    }

    public function reactivate(Request $request, string $id)
    {
        return response()->json($this->accounts->setActive($id, $this->role($request), true, $this->account($request)->Id));
    }
}
