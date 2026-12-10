<?php

namespace Tests\Support;

use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Browser-like client: keeps the session cookie and sends the header the web application sends. */
class ApiClient
{
    public ?string $cookie = null;

    /** @var array<string, string> */
    public array $headers = ['HTTP_X_GYMPARK_REQUEST' => '1'];

    public function __construct(private TestCase $test) {}

    public function get(string $path): TestResponse
    {
        return $this->send('GET', $path);
    }

    public function post(string $path, array $data = []): TestResponse
    {
        return $this->send('POST', $path, $data);
    }

    public function put(string $path, array $data = []): TestResponse
    {
        return $this->send('PUT', $path, $data);
    }

    public function delete(string $path): TestResponse
    {
        return $this->send('DELETE', $path);
    }

    private function send(string $method, string $path, ?array $data = null): TestResponse
    {
        $server = $this->headers + ['HTTP_ACCEPT' => 'application/json'];
        $content = null;
        if ($data !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
            $content = json_encode($data === [] ? new \stdClass : $data);
        }
        $response = $this->test->call($method, "/api/$path", [], $this->cookie === null ? [] : ['gympark_access' => $this->cookie], [], $server, $content);
        $set = $response->getCookie('gympark_access', false);
        if ($set !== null) {
            $this->cookie = $set->getValue() ?: null;
        }

        return $response;
    }
}
