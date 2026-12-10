<?php

namespace App\Http\Controllers;

use App\Services\BookingService;
use App\Services\CourseService;
use App\Support\ApiException;
use App\Support\Input;
use Illuminate\Http\Request;

class CoursesController extends Controller
{
    public function __construct(private CourseService $courses, private BookingService $bookings) {}

    /* /api/courses */

    public function index()
    {
        return response()->json($this->courses->courses(false));
    }

    public function manage()
    {
        return response()->json($this->courses->courses(true));
    }

    private function course(Request $request): array
    {
        $input = Input::json($request);
        $values = [
            'Name' => $input->string('Name', required: true, max: 150),
            'Description' => $input->string('Description', implicit: true, max: 2000),
            'Category' => $input->string('Category', implicit: true, max: 80),
            'CoachName' => $input->string('CoachName', max: 150),
            'DefaultDurationMinutes' => $input->int('DefaultDurationMinutes', min: 15, max: 240),
            'DefaultCapacity' => $input->int('DefaultCapacity', min: 1, max: 1000),
            'ReservationRequired' => $input->bool('ReservationRequired'),
            'WomenOnly' => $input->bool('WomenOnly'),
            'Active' => $input->bool('Active'),
            'PubliclyVisible' => $input->bool('PubliclyVisible'),
            'ImageUrl' => $input->string('ImageUrl', max: 500),
            'Notes' => $input->string('Notes', max: 2000),
        ];
        $input->check();

        return $values;
    }

    public function store(Request $request)
    {
        return response()->json($this->courses->saveCourse($this->course($request), $this->account($request)->Id));
    }

    public function update(Request $request, string $id)
    {
        return response()->json($this->courses->saveCourse($this->course($request), $this->account($request)->Id, $id));
    }

    /* /api/class-series */

    public function series()
    {
        return response()->json($this->courses->series());
    }

    private function seriesInput(Request $request): array
    {
        $input = Input::json($request);
        $values = [
            'courseId' => $input->guid('CourseId'),
            'startDate' => $input->date('StartDate'),
            'endDate' => $input->optionalDate('EndDate'),
            'recurrence' => $input->string('Recurrence', required: true),
            'weekdays' => $input->intList('Weekdays'),
            'startTime' => $input->time('StartTime'),
            'durationMinutes' => $input->int('DurationMinutes', min: 15, max: 240),
            'capacity' => $input->int('Capacity', min: 1, max: 1000),
            'active' => $input->bool('Active'),
            'effectiveFrom' => $input->optionalDate('EffectiveFrom'),
        ];
        $input->check();

        return $values;
    }

    public function storeSeries(Request $request)
    {
        return response()->json($this->courses->saveSeries($this->seriesInput($request), $this->account($request)->Id));
    }

    public function updateSeries(Request $request, string $id)
    {
        return response()->json($this->courses->saveSeries($this->seriesInput($request), $this->account($request)->Id, $id));
    }

    public function generate()
    {
        $this->courses->ensureHorizon();

        return response()->noContent();
    }

    /* /api/class-sessions */

    public function sessions(Request $request)
    {
        return response()->json($this->courses->list($this->queryDate($request, 'from'), $this->queryDate($request, 'to'), false));
    }

    public function manageSessions(Request $request)
    {
        return response()->json($this->courses->list($this->queryDate($request, 'from'), $this->queryDate($request, 'to'), true));
    }

    public function session(string $id)
    {
        return response()->json($this->courses->session($id, false));
    }

    public function updateSession(Request $request, string $id)
    {
        $input = Input::json($request);
        $values = [
            'startsAt' => $input->instant('StartsAt'),
            'endsAt' => $input->instant('EndsAt'),
            'capacity' => $input->int('Capacity', min: 1, max: 1000),
            'coachOverride' => $input->string('CoachOverride', max: 150),
            'notesOverride' => $input->string('NotesOverride', max: 2000),
        ];
        $input->check();

        return response()->json($this->courses->editSession($id, $values, $this->account($request)->Id));
    }

    public function cancelSession(Request $request, string $id)
    {
        $this->courses->cancelSession($id, $this->account($request)->Id);

        return response()->noContent();
    }

    public function participants(string $id)
    {
        return response()->json($this->bookings->list($id, null, true));
    }

    public function book(Request $request, string $id)
    {
        $input = Input::json($request);
        $member = $input->guid('MemberId');
        $input->check();

        return response()->json($this->bookings->book($id, $member, $this->account($request)->Id, true));
    }

    public function cancelBooking(Request $request, string $id, string $memberId)
    {
        $this->bookings->cancel($id, $memberId, $this->account($request)->Id);

        return response()->noContent();
    }

    /* /api/me/class-reservations */

    public function myReservations(Request $request)
    {
        return response()->json($this->bookings->list(null, $this->account($request)->MemberId, false));
    }

    public function myBook()
    {
        throw new ApiException(410, 'Les réservations adhérent se font désormais dans l’espace Spinning.');
    }

    public function myCancel(Request $request, string $sessionId)
    {
        $account = $this->account($request);
        $this->bookings->cancel($sessionId, $account->MemberId, $account->Id);

        return response()->noContent();
    }
}
