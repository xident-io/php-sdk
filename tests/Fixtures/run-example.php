<?php

/**
 * Runs one example as a site would, and prints what it did.
 *
 * Laravel, Symfony and WordPress are small stand-ins with only what the examples
 * use. The package itself is the real one: only its HTTP transport is replaced,
 * so no request leaves this process.
 *
 * argv[1]: JSON {"example", "user": id or null, "token", "status", "body",
 *                "webhook": {"body", "signature"}, "secret": string or null}
 *          A token that is null means that the address has none.
 * stdout:  JSON {"answer": a route, an address or an HTTP status, "granted", "page"}
 */

declare(strict_types=1);

namespace Illuminate\Http {
    final class RedirectResponse
    {
        public function __construct(public string $to = '') {}
        public function route(string $name): self { return new self($name); }
    }
    final class Request
    {
        public function user(): ?object { return test_user(); }
        public function input(string $key): ?string { return \test_query($key); }
        public function validate(array $rules): array { return ['token' => $this->input('token') ?? throw new \Stopped('back')]; }
    }
    function test_user(): ?object
    {
        $id = \Run::$job['user'];
        return $id === null ? null : new class ($id) {
            public function __construct(public string $id) {}
            public function update(array $values): void { \Run::$granted = $values['age_verified'] === true; }
        };
    }
}

namespace App\Http\Controllers {
    class Controller {}
}

namespace Symfony\Component\HttpFoundation {
    class Response
    {
        public const HTTP_SERVICE_UNAVAILABLE = 503;
        public function __construct(public string $page = '', public int $status = 200) {}
    }
    final class RedirectResponse extends Response
    {
        public function __construct(public string $to) {}
    }
    final class Request
    {
        public object $query;
        public function __construct() { $this->query = new class { public function get(string $key, string $or = ''): string { return \test_query($key) ?? $or; } }; }
        public function getSession(): object
        {
            return new class { public function set(string $key, mixed $value): void { \Run::$granted = \Run::$granted || ($key === 'age_verified' && $value === true); } };
        }
    }
}

namespace Symfony\Component\Routing\Attribute {
    #[\Attribute]
    final class Route { public function __construct(string $path, string $name = '') {} }
}

namespace Symfony\Bundle\FrameworkBundle\Controller {
    abstract class AbstractController
    {
        protected function getUser(): ?object
        {
            $id = \Run::$job['user'];
            return $id === null ? null : new class ($id) {
                public function __construct(private string $id) {}
                public function getUserIdentifier(): string { return $this->id; }
            };
        }
        protected function denyAccessUnlessGranted(string $what): void { if ($this->getUser() === null) { throw new \Stopped('login'); } }
        protected function createAccessDeniedException(string $page): \Stopped { return new \Stopped(403, $page); }
        protected function redirectToRoute(string $name): \Symfony\Component\HttpFoundation\RedirectResponse { return new \Symfony\Component\HttpFoundation\RedirectResponse($name); }
    }
}

namespace {
    use Xident\SDK\Client;
    use Xident\SDK\Tests\Helpers\MockTransport;

    require __DIR__ . '/../../vendor/autoload.php';

    final class Run
    {
        /** @var array<string, mixed> */
        public static array $job;
        public static bool $granted = false;
        public static string|int|null $answer = null;
        public static string $page = '';
        /** @var array<string, callable> what add_filter() of WordPress got */
        public static array $filters = [];
    }

    /** What abort(), wp_die() and a refused access do: they end the request. */
    final class Stopped extends \RuntimeException
    {
        public function __construct(public string|int $answer, string $page = '') { parent::__construct($page); }
    }

    function test_client(string $apiKey): Client
    {
        $transport = (new MockTransport())->queueResponse(Run::$job['status'], Run::$job['body']);
        return new Client(apiKey: $apiKey, maxRetries: 0, transport: $transport);
    }
    /** The address of every run carries the hint: no example may believe it. */
    function test_query(string $key): ?string { return ['token' => Run::$job['token'], 'xident_review' => 'pending', 'status' => 'canceled'][$key] ?? null; }
    function test_filter_input(int $from, string $key, int $filter): ?string { return test_query($key); }

    // Laravel
    function config(string $key): string { return 'sk_test_x'; }
    function redirect(): \Illuminate\Http\RedirectResponse { return new \Illuminate\Http\RedirectResponse(); }
    function report(\Throwable $e): void {}
    function now(): string { return 'now'; }
    /** Laravel's own error pages show the text of a 403, and never the text of a 503. A response is sent as it is. */
    function abort(int|Stopped $status, string $page = ''): never { throw $status instanceof Stopped ? $status : new Stopped($status, $status === 503 ? 'Service Unavailable' : $page); }
    function response(string $page, int $status): Stopped { return new Stopped($status, $page); }
    function abort_if(bool $if, int $status, string $page = ''): void { if ($if) { abort($status, $page); } }

    // WordPress
    function shortcode_atts(array $a, array $b): array { return $a; }
    function add_shortcode(string $name, callable $do): void {}
    function add_action(string $name, callable $do): void { if ($name === 'template_redirect') { $do(); } }
    function is_page(string $name): bool { return $name === 'xident-callback'; }
    function get_option(string $name, mixed $or): mixed { return $name === 'xident_secret_key' ? 'sk_test_x' : $or; }
    function get_current_user_id(): int { return (int)Run::$job['user']; }
    function add_filter(string $name, callable $do): void { Run::$filters[$name] = $do; }
    /**
     * The cookie that WordPress checks here goes only to /wp-admin, so on any other
     * page it takes a signed-in person for a stranger. The cookie "logged_in" goes
     * to every page, and a filter chooses it.
     */
    function auth_redirect(): void
    {
        $cookie = (Run::$filters['auth_redirect_scheme'] ?? static fn (): string => '')();
        if (Run::$job['user'] === null || $cookie !== 'logged_in') { throw new Stopped('login'); }
    }
    function home_url(string $path): string { return $path; }
    function wp_redirect(string $to): void { Run::$answer = $to; }
    function wp_die(string $page, string $title = '', array $args = []): never { throw new Stopped($args['response'] ?? 500, $page); }
    function update_user_meta(int $user, string $key, mixed $value): void { Run::$granted = Run::$granted || ($key === 'age_verified' && $value === true); }

    /** The source of an example, with the few things replaced that only a web server has. */
    function source(string $example): string
    {
        $root = dirname(__DIR__, 2);
        if ($example === 'README') {
            preg_match('~```php\n((?://[^\n]*\n)*class VerificationController.*?)```~s', (string)file_get_contents($root . '/README.md'), $found);
            $code = "namespace App\\Http\\Controllers;\nuse Illuminate\\Http\\Request;\n" . $found[1];
        } else {
            $code = substr((string)file_get_contents("$root/examples/$example.php"), strlen('<?php'));
        }
        return strtr($code, [
            'new Client(' => 'test_client(',
            'new \Xident\SDK\Client(' => 'test_client(',
            'filter_input(' => 'test_filter_input(',
            '__DIR__' => var_export("$root/examples", true),
            "file_get_contents('php://input')" => "Run::\$job['webhook']['body']",
            'session_start();' => "\$_SESSION = ['xident_user_id' => Run::\$job['user']];",
        ]);
    }

    Run::$job = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
    $example = Run::$job['example'];
    ini_set('error_log', '/dev/null');
    putenv('XIDENT_SECRET_KEY=sk_test_x');
    putenv(Run::$job['secret'] === null ? 'XIDENT_WEBHOOK_SECRET' : 'XIDENT_WEBHOOK_SECRET=' . Run::$job['secret']);
    $_ENV['XIDENT_SECRET_KEY'] = 'sk_test_x';
    $_SERVER['HTTP_X_XIDENT_SIGNATURE'] = Run::$job['webhook']['signature'] ?? '';

    // Some examples end with exit, so the answer is printed at the very end.
    ob_start();
    register_shutdown_function(static function (): void {
        $page = Run::$page . ob_get_clean();
        $status = http_response_code();
        echo json_encode([
            'answer' => Run::$answer ?? (is_int($status) ? $status : 200),
            'granted' => Run::$granted,
            'page' => $page,
        ], JSON_THROW_ON_ERROR);
    });

    try {
        eval(source($example));
        if ($example === 'laravel' || $example === 'README') {
            Run::$answer = (new \App\Http\Controllers\VerificationController())->callback(new \Illuminate\Http\Request())->to;
        } elseif ($example === 'symfony') {
            $response = (new \App\Controller\VerificationController())->callback(new \Symfony\Component\HttpFoundation\Request());
            Run::$answer = $response->to ?? $response->status;
            Run::$page = $response->page ?? '';
        }
    } catch (Stopped $e) {
        Run::$answer = $e->answer;
        Run::$page = $e->getMessage();
    } catch (\Throwable $e) { // a mistake in the example must not look like an answer
        Run::$answer = get_class($e) . ': ' . $e->getMessage();
    }
}
