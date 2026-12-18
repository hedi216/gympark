<?php

namespace App\Http\Controllers;

use App\Services\SpinningService;
use App\Support\Input;
use Illuminate\Http\Request;

class SpinningController extends Controller
{
    public function __construct(private SpinningService $spinning) {}

    private function actor(Request $request): string
    {
        return $this->account($request)->Id;
    }

    private function member(Request $request): string
    {
        return $this->account($request)->MemberId;
    }

    public function sessions()
    {
        return response()->json($this->spinning->sessions());
    }

    public function session(Request $request, string $id)
    {
        $account = $this->account($request);

        return response()->json($this->spinning->session($id, $account->Role === 'MEMBER' ? $account->MemberId : null));
    }

    public function dashboard(Request $request)
    {
        return response()->json($this->spinning->dashboard($this->member($request)));
    }

    public function reservations(Request $request)
    {
        return response()->json($this->spinning->mine($this->member($request)));
    }

    public function book(Request $request, string $id)
    {
        $input = Input::json($request);
        $bike = $input->guid('BikeId');
        $input->check();

        return response()->json($this->spinning->book($id, $bike, $this->member($request)));
    }

    public function cancel(Request $request, string $id)
    {
        $this->spinning->cancel($id, $this->member($request));

        return response()->noContent();
    }

    public function layouts()
    {
        return response()->json($this->spinning->layouts());
    }

    public function createLayout(Request $request)
    {
        $input = Input::json($request);
        $values = [
            'bikes' => $input->objects('Bikes', fn (Input $b) => [
                'bikeId' => $b->optionalGuid('BikeId'),
                'row' => $b->int('Row', min: 0),
                'column' => $b->int('Column', min: 0),
            ], 1),
            'baseLayoutId' => $input->optionalGuid('BaseLayoutId'),
        ];
        $input->check();

        return response()->json($this->spinning->createLayout($values, $this->actor($request)));
    }

    private function sessionInput(Request $request): array
    {
        $input = Input::json($request);
        $values = ['layoutId' => $input->guid('LayoutId'), 'startsAt' => $input->instant('StartsAt'), 'endsAt' => $input->instant('EndsAt')];
        $input->check();

        return $values;
    }

    public function createSession(Request $request)
    {
        return response()->json($this->spinning->createSession($this->sessionInput($request), $this->actor($request)));
    }

    public function participants(string $id)
    {
        return response()->json($this->spinning->participants($id));
    }

    public function attendance(Request $request, string $id)
    {
        $input = Input::json($request);
        $status = $input->string('Status', required: true, regex: 'Present|Absent');
        $input->check();
        $this->spinning->attendance($id, $status, $this->actor($request));

        return response()->noContent();
    }

    public function resetSanction(Request $request, string $id)
    {
        $this->spinning->reset($id, $this->actor($request));

        return response()->noContent();
    }

    public function memberAudit(string $id)
    {
        return response()->json($this->spinning->auditHistory($id));
    }

    public function policy()
    {
        return response()->json($this->spinning->policy());
    }

    public function setPolicy(Request $request)
    {
        $input = Input::json($request);
        $values = [
            'cancellationEnabled' => $input->bool('CancellationEnabled'),
            'cancellationDeadlineHours' => $input->int('CancellationDeadlineHours', min: 0),
            'sanctionsEnabled' => $input->bool('SanctionsEnabled', true),
            'sanctionThreshold' => $input->int('SanctionThreshold', 2, min: 1),
        ];
        $input->check();

        return response()->json($this->spinning->setPolicy($values, $this->actor($request)));
    }

    public function overview()
    {
        return response()->json($this->spinning->overview());
    }

    public function memberDetails(string $id)
    {
        return response()->json($this->spinning->memberDetails($id));
    }

    public function manageSessions(Request $request)
    {
        return response()->json($this->spinning->manageSessions($this->queryDate($request, 'from'), $this->queryDate($request, 'to')));
    }

    private function scheduleInput(Request $request): array
    {
        $input = Input::json($request);
        $values = [
            'layoutId' => $input->guid('LayoutId'), 'startDate' => $input->date('StartDate'), 'endDate' => $input->date('EndDate'),
            'weekdays' => $input->intList('Weekdays'), 'startTime' => $input->time('StartTime'), 'endTime' => $input->time('EndTime'),
        ];
        $input->check();

        return $values;
    }

    public function previewSchedule(Request $request)
    {
        return response()->json($this->spinning->previewSchedule($this->scheduleInput($request)));
    }

    public function schedule(Request $request)
    {
        return response()->json($this->spinning->schedule($this->scheduleInput($request), $this->actor($request)));
    }

    public function updateSession(Request $request, string $id)
    {
        $this->spinning->editSession($id, $this->sessionInput($request), $this->actor($request));

        return response()->noContent();
    }

    public function cancelSession(Request $request, string $id)
    {
        $this->spinning->cancelSession($id, $this->actor($request));

        return response()->noContent();
    }

    public function staffBook(Request $request, string $id)
    {
        $input = Input::json($request);
        $member = $input->guid('MemberId');
        $bike = $input->guid('BikeId');
        $input->check();

        return response()->json($this->spinning->book($id, $bike, $member, $this->actor($request)));
    }

    public function attendanceBatch(Request $request, string $id)
    {
        $input = Input::json($request);
        $entries = $input->objects('Entries', fn (Input $e) => [
            'reservationId' => $e->guid('ReservationId'),
            'status' => $e->string('Status', required: true, regex: 'Present|Absent'),
        ]);
        $input->check();
        $this->spinning->attendanceBatch($id, $entries, $this->actor($request));

        return response()->noContent();
    }

    public function globalAudit(Request $request)
    {
        return response()->json($this->spinning->globalAudit($this->queryInt($request, 'page', 1)));
    }
}
