<?php

namespace App\Http\Controllers;

use App\Services\BillingService;
use App\Services\ServiceGate;
use App\Support\ApiException;
use App\Support\Input;
use App\Support\Str;
use App\Support\Time;
use App\Support\ValidationProblem;
use Illuminate\Http\Request;

/** Provider module. Every route except banners and the public status is Super Admin only (see routes/api.php). */
class BillingController extends Controller
{
    public function __construct(private BillingService $billing) {}

    private function actor(Request $request): string
    {
        return $this->account($request)->Id;
    }

    /** Sensitive operations need an explicit `confirm: true`, so a stray request can never trigger them. */
    private function confirmed(Request $request): Input
    {
        $input = Input::json($request);
        $confirm = $input->bool('Confirm');
        $input->check();
        if (! $confirm) {
            throw new ApiException(400, 'Confirmation explicite requise.');
        }

        return $input;
    }

    private function dueInput(Request $request, bool $creating): array
    {
        $input = Input::json($request);
        $title = Str::trim($input->string('Title', required: true, max: 200));
        $amount = $input->money('Amount');
        $dueDate = $input->optionalDate('DueDate');
        $values = [
            'suspensionDate' => $input->optionalDate('SuspensionDate'), 'showBanner' => $input->bool('ShowBanner', true),
            'remindersEnabled' => $input->bool('RemindersEnabled', true), 'isRecurring' => $input->bool('IsRecurring'),
            'suspendApp' => $input->bool('SuspendApp'), 'suspendSite' => $input->bool('SuspendSite'),
            'isPaid' => $creating && $input->bool('IsPaid'),
        ];
        $input->check();
        if ($dueDate === null) {
            throw new ValidationProblem(['dueDate' => ['La date limite de paiement est obligatoire.']]);
        }

        return ['title' => $title, 'amount' => $amount, 'dueDate' => $dueDate] + $values;
    }

    /** Read-only list for ADMIN and SUPER_ADMIN (route middleware gym:admin). */
    public function payments(): array
    {
        return $this->billing->payments();
    }

    public function dashboard()
    {
        return response()->json($this->billing->dashboard());
    }

    public function dues(Request $request)
    {
        return response()->json($this->billing->list($this->queryBool($request, 'archived') ?? false));
    }

    public function due(string $id)
    {
        return response()->json($this->billing->show($id));
    }

    public function storeDue(Request $request)
    {
        return response()->json($this->billing->create($this->dueInput($request, true), $this->actor($request)), 201);
    }

    public function updateDue(Request $request, string $id)
    {
        return response()->json($this->billing->update($id, $this->dueInput($request, false), $this->actor($request)));
    }

    public function archiveDue(Request $request, string $id)
    {
        $this->confirmed($request);

        return response()->json($this->billing->archive($id, $this->actor($request)));
    }

    public function payDue(Request $request, string $id)
    {
        return response()->json($this->billing->pay($id, $this->actor($request)));
    }

    public function unpayDue(Request $request, string $id)
    {
        $this->confirmed($request);

        return response()->json($this->billing->unpay($id, $this->actor($request)));
    }

    public function services()
    {
        return response()->json($this->billing->services());
    }

    public function suspendService(Request $request, string $service)
    {
        $input = Input::json($request);
        $confirm = $input->bool('Confirm');
        $note = $input->string('Note', max: 200);
        $input->check();
        if (! $confirm) {
            throw new ApiException(400, 'Confirmation explicite requise.');
        }

        return response()->json($this->billing->setService($service, true, Str::blank($note) ? null : Str::trim($note), $this->actor($request)));
    }

    public function resumeService(Request $request, string $service)
    {
        $this->confirmed($request);

        return response()->json($this->billing->setService($service, false, null, $this->actor($request)));
    }

    public function recipients()
    {
        return response()->json($this->billing->recipients());
    }

    private function recipientInput(Request $request): array
    {
        $input = Input::json($request);
        $email = Str::trim($input->string('Email', required: true, max: 254, email: true));
        $active = $input->bool('IsActive', true);
        $input->check();
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ValidationProblem(['email' => ['Adresse e-mail invalide.']]);
        }

        return [$email, $active];
    }

    public function addRecipient(Request $request)
    {
        [$email, $active] = $this->recipientInput($request);

        return response()->json($this->billing->addRecipient($email, $active, $this->actor($request)), 201);
    }

    public function updateRecipient(Request $request, string $id)
    {
        [$email, $active] = $this->recipientInput($request);

        return response()->json($this->billing->updateRecipient($id, $email, $active, $this->actor($request)));
    }

    public function deleteRecipient(Request $request, string $id)
    {
        $this->billing->deleteRecipient($id, $this->actor($request));

        return response()->noContent();
    }

    public function notifications(Request $request)
    {
        return response()->json($this->billing->notifications($this->queryInt($request, 'page', 1)));
    }

    public function audit(Request $request)
    {
        return response()->json($this->billing->audit($this->queryInt($request, 'page', 1)));
    }

    /** Gym Park administrator only: amounts and commercial information never reach another role. */
    public function banners()
    {
        return response()->json($this->billing->banners());
    }

    /** Anonymous: availability only, never a reason. */
    public function status()
    {
        return response()->json(['app' => ! ServiceGate::isSuspended('app'), 'checkedAt' => Time::iso(Time::now())]);
    }
}
