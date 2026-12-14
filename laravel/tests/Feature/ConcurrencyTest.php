<?php

namespace Tests\Feature;

use App\Support\Time;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Simultaneous requests against a real multi-process PHP server sharing the test database. */
class ConcurrencyTest extends TestCase
{
    private $server;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelBack();
        \Carbon\CarbonImmutable::setTestNow();
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = parse_url('tcp://'.stream_socket_get_name($socket, false), PHP_URL_PORT);
        fclose($socket);
        $this->base = "http://127.0.0.1:$port/api/";
        $database = config('database.connections.'.config('database.default'));
        $environment = array_merge(getenv(), [
            'APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'CACHE_STORE' => 'array', 'LOG_CHANNEL' => 'null',
            'DB_CONNECTION' => config('database.default'), 'DB_HOST' => $database['host'], 'DB_PORT' => (string) $database['port'],
            'DB_DATABASE' => $database['database'], 'DB_USERNAME' => $database['username'], 'DB_PASSWORD' => (string) $database['password'],
            'GYMPARK_JWT_KEY' => config('gym.jwt_key'), 'FRONTEND_ORIGINS' => 'http://localhost:5190', 'PHP_CLI_SERVER_WORKERS' => '8',
        ]);
        $router = base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php');
        // "exec" so that the process we terminate is the server itself.
        $this->server = proc_open('exec '.escapeshellarg(PHP_BINARY)." -S 127.0.0.1:$port ".escapeshellarg($router),
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, public_path(), $environment);
        for ($i = 0; $i < 100; $i++) {
            if (@file_get_contents($this->base.'health') !== false) {
                return;
            }
            usleep(100000);
        }
        $this->fail('The test server did not start.');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            $pid = proc_get_status($this->server)['pid'];
            $workers = array_filter(array_map('intval', explode("\n", (string) shell_exec('pgrep -P '.(int) $pid))));
            proc_terminate($this->server);
            foreach ($workers as $worker) {
                posix_kill($worker, 15);
            }
            proc_close($this->server);
        }
        parent::tearDown();
    }

    private function request(string $path, array $data, ?string $cookie): \CurlHandle
    {
        $handle = curl_init($this->base.$path);
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 60,
            CURLOPT_POSTFIELDS => json_encode((object) $data),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-GymPark-Request: 1'],
            CURLOPT_COOKIE => $cookie === null ? '' : "gympark_access=$cookie"]);

        return $handle;
    }

    /** @return int[] statuses of requests fired at the same instant, sorted */
    private function race(array $requests): array
    {
        $multi = curl_multi_init();
        $handles = array_map(fn ($r) => $this->request(...$r), $requests);
        foreach ($handles as $handle) {
            curl_multi_add_handle($multi, $handle);
        }
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.1);
        } while ($running > 0);
        $statuses = array_map(fn ($h) => curl_getinfo($h, CURLINFO_RESPONSE_CODE), $handles);
        sort($statuses);

        return $statuses;
    }

    private function assertSingleWinner(array $statuses, string $what): void
    {
        $this->assertSame(1, count(array_filter($statuses, fn ($s) => $s >= 200 && $s < 300)), "$what: ".implode(',', $statuses));
        $this->assertSame(count($statuses) - 1, count(array_filter($statuses, fn ($s) => $s === 409)), "$what: ".implode(',', $statuses));
    }

    public function test_simultaneous_requests_never_overbook_or_duplicate(): void
    {
        $admin = $this->admin();
        $members = [];
        for ($i = 0; $i < 6; $i++) {
            [$client, $account] = $this->createAccount($admin, 'members', "racer$i");
            $members[] = ['cookie' => $client->cookie, 'id' => $account['memberId']];
        }

        // Last place of a class: six staff bookings at once.
        $course = $admin->post('courses', ['name' => 'Race', 'description' => 'Race', 'category' => 'Fitness', 'defaultDurationMinutes' => 60,
            'defaultCapacity' => 1, 'reservationRequired' => true, 'active' => true, 'publiclyVisible' => true])->json('id');
        $date = Time::addDays(Time::today(), 2);
        $admin->post('class-series', ['courseId' => $course, 'startDate' => $date, 'recurrence' => 'Once', 'weekdays' => [],
            'startTime' => '09:00:00', 'durationMinutes' => 60, 'capacity' => 1, 'active' => true])->assertSuccessful();
        $session = $this->anonymous()->get("class-sessions?from=$date&to=$date")->json('0.id');
        $this->assertSingleWinner($this->race(array_map(fn ($m) => ["class-sessions/$session/reservations", ['memberId' => $m['id']], $admin->cookie], $members)), 'class capacity');

        $layout = $admin->post('spinning/layouts', ['bikes' => [['row' => 0, 'column' => 0], ['row' => 0, 'column' => 1], ['row' => 0, 'column' => 2],
            ['row' => 0, 'column' => 3], ['row' => 0, 'column' => 4], ['row' => 0, 'column' => 5]]])->assertSuccessful()->json();
        $schedule = ['layoutId' => $layout['id'], 'startDate' => Time::addDays($date, 1), 'endDate' => Time::addDays($date, 2), 'weekdays' => range(0, 6),
            'startTime' => '18:00:00', 'endTime' => '19:00:00'];
        $this->assertSingleWinner($this->race(array_fill(0, 4, ['spinning/schedule', $schedule, $admin->cookie])), 'recurring schedule');
        [$first, $second] = array_column($admin->get('spinning/manage/sessions')->json(), 'id');

        $bike = $layout['bikes'][0]['bikeId'];
        $this->assertSingleWinner($this->race(array_map(fn ($m) => ["spinning/sessions/$first/reservations", ['bikeId' => $bike], $m['cookie']], $members)), 'same bike');
        $this->assertSingleWinner($this->race(array_map(fn ($b) => ["spinning/sessions/$second/reservations", ['bikeId' => $b['bikeId']], $members[0]['cookie']], $layout['bikes'])), 'same member');
        $this->assertSingleWinner($this->race(array_fill(0, 6, ['members', ['email' => 'twin@test.local'], $admin->cookie])), 'same email');
    }

    public function test_two_or_three_people_on_the_same_bike_get_exactly_one_reservation(): void
    {
        $admin = $this->admin();
        $members = [];
        for ($i = 0; $i < 3; $i++) {
            [$client, $account] = $this->createAccount($admin, 'members', "rider$i");
            $members[] = ['client' => $client, 'cookie' => $client->cookie, 'id' => $account['memberId']];
        }
        $layout = $admin->post('spinning/layouts', ['bikes' => [['row' => 0, 'column' => 0], ['row' => 0, 'column' => 1]]])->assertSuccessful()->json();
        $start = Time::addDays(Time::today(), 3);
        $admin->post('spinning/schedule', ['layoutId' => $layout['id'], 'startDate' => $start, 'endDate' => Time::addDays($start, 11),
            'weekdays' => range(0, 6), 'startTime' => '18:00:00', 'endTime' => '19:00:00'])->assertSuccessful();
        $sessions = array_column($admin->get('spinning/manage/sessions')->json(), 'id');
        $this->assertCount(12, $sessions);
        $bike = $layout['bikes'][0]['bikeId'];
        $book = fn (string $session, array $m) => ["spinning/sessions/$session/reservations", ['bikeId' => $bike], $m['cookie']];
        $holders = fn (string $session) => DB::table('SpinReservations')->where('SessionId', $session)->where('BikeId', $bike)
            ->where('Status', 'Confirmed')->pluck('MemberId');

        // Repeated rounds: a race that is only sometimes safe must not pass by luck.
        foreach ([2, 2, 2, 2, 2, 3, 3, 3, 3, 3] as $round => $people) {
            $session = $sessions[$round];
            $this->assertSingleWinner($this->race(array_map(fn ($m) => $book($session, $m), array_slice($members, 0, $people))), "$people members, round $round");
            $this->assertCount(1, $holders($session), "database, round $round");
        }

        // The reception books the bike for one member while another member takes it.
        $session = $sessions[10];
        $this->assertSingleWinner($this->race([
            ["spinning/sessions/$session/staff-reservations", ['memberId' => $members[0]['id'], 'bikeId' => $bike], $admin->cookie],
            $book($session, $members[1]),
        ]), 'staff against member');
        $this->assertCount(1, $holders($session));

        // A bike freed by a cancellation can be taken again, still by one person only.
        $session = $sessions[11];
        $reservation = $members[0]['client']->post("spinning/sessions/$session/reservations", ['bikeId' => $bike])->assertSuccessful()->json('id');
        $members[0]['client']->delete("spinning/reservations/$reservation")->assertSuccessful();
        $this->assertCount(0, $holders($session));
        $this->assertSingleWinner($this->race([$book($session, $members[1]), $book($session, $members[2])]), 'freed bike');
        $this->assertCount(1, $holders($session));
    }
}
