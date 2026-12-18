<?php

namespace DreamFactory\Core\Database\Tests\Records;

use DreamFactory\Core\Database\Components\BinaryUrlReader;
use DreamFactory\Core\Exceptions\BadRequestException;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which URLs a binary field value may point to, and how their content is read.
 *
 * Hosts on private networks are read when they are listed in df.outbound_allowed_hosts (DF_OUTBOUND_ALLOWED_HOSTS).
 * The content tests run a local PHP built-in web server on 127.0.0.1 and reach it under a host name that only
 * the reader's own resolver knows, so they also show that requests connect to the checked address.
 */
class BinaryUrlReaderTest extends TestCase
{
    private static $server;
    private static int $port = 0;
    private static string $docRoot = '';
    private ?Container $previous = null;

    protected function setUp(): void
    {
        $this->previous = Container::getInstance();
        $this->listHosts('');
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);
    }

    private function listHosts(string $hosts): void
    {
        $app = new Container();
        $app->instance('config', new Repository(['df' => ['outbound_allowed_hosts' => $hosts]]));
        Container::setInstance($app);
    }

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open')) {
            return;
        }
        self::$docRoot = sys_get_temp_dir() . '/binary-url-reader-' . getmypid();
        @mkdir(self::$docRoot);
        file_put_contents(self::$docRoot . '/router.php', <<<'PHP'
<?php
switch (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) {
    case '/marker':
        echo 'MARKER';
        break;
    case '/to-marker':
        header('Location: /marker', true, 302);
        break;
    case '/to-other-host':
        header('Location: http://10.0.0.5/marker', true, 302);
        break;
    case '/loop':
        header('Location: /loop', true, 302);
        break;
    default:
        http_response_code(404);
        echo 'none';
}
PHP);
        for ($try = 0; ($try < 5) && !self::$server; $try++) {
            $port = random_int(20000, 60000);
            $process = proc_open(
                [PHP_BINARY, '-S', "127.0.0.1:$port", self::$docRoot . '/router.php'],
                [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
                $pipes
            );
            for ($wait = 0; $wait < 50; $wait++) {
                if ($socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1)) {
                    fclose($socket);
                    self::$server = $process;
                    self::$port = $port;
                    break;
                }
                usleep(100000);
            }
            if (!self::$server) {
                proc_terminate($process);
            }
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
        @unlink(self::$docRoot . '/router.php');
        @rmdir(self::$docRoot);
    }

    private function serverUrl(string $path): string
    {
        if (!self::$server) {
            $this->markTestSkipped('The local web server could not be started.');
        }

        return 'http://files.example.test:' . self::$port . $path;
    }

    public static function publicAddresses(): array
    {
        return [
            ['8.8.8.8'],
            ['93.184.215.14'],
            ['2606:4700::1111'],
            ['2001:4860:4860::8888'],
            ['64:ff9b::808:808'],
        ];
    }

    #[DataProvider('publicAddresses')]
    public function testPublicAddresses(string $address): void
    {
        $this->assertTrue(BinaryUrlReader::isPublicAddress($address));
    }

    public static function otherAddresses(): array
    {
        return [
            'loopback'            => ['127.0.0.1'],
            'private 10/8'        => ['10.1.2.3'],
            'private 172.16/12'   => ['172.16.0.1'],
            'private 192.168/16'  => ['192.168.1.1'],
            'link-local'          => ['169.254.0.10'],
            'shared 100.64/10'    => ['100.64.0.1'],
            'unspecified'         => ['0.0.0.0'],
            'documentation'       => ['192.0.2.1'],
            'IPv6 loopback'       => ['::1'],
            'IPv4-mapped'         => ['::ffff:127.0.0.1'],
            'IPv6 link-local'     => ['fe80::1'],
            'IPv6 unique local'   => ['fd00::1'],
            'NAT64 of loopback'   => ['64:ff9b::7f00:1'],
            '6to4'                => ['2002:7f00:1::1'],
            'multicast'           => ['224.0.0.1'],
            'IPv4-compatible'     => ['::7f00:1'],
            'IPv4-translated'     => ['::ffff:0:7f00:1'],
            'local-use NAT64'     => ['64:ff9b:1::7f00:1'],
            'site-local'          => ['fec0::1'],
            'IPv6 multicast'      => ['ff02::1'],
            'IPv6 documentation'  => ['3fff::1'],
            'IPv6 dummy prefix'   => ['100:0:0:1::1'],
            'SRv6 SIDs'           => ['5f00::1'],
        ];
    }

    #[DataProvider('otherAddresses')]
    public function testAddressesOutsidePublicRanges(string $address): void
    {
        $this->assertFalse(BinaryUrlReader::isPublicAddress($address));
    }

    public static function urlValues(): array
    {
        return [
            'http'          => ['http://files.example.test/a.png', true],
            'https'         => ['https://files.example.test/a.png', true],
            'base64'        => ['TUFSS0VS', false],
            'base64 padded' => ['TUFSS0VSIQ==', false],
            'empty'         => ['', false],
            'not a string'  => [42, false],
        ];
    }

    #[DataProvider('urlValues')]
    public function testUrlValuesAreToldApartFromBase64($value, bool $isUrl): void
    {
        $this->assertSame($isUrl, BinaryUrlReader::isUrl($value));
    }

    public static function switchValues(): array
    {
        return [
            'unset'        => [null, true],
            'empty'        => ['', true],
            'true'         => [true, true],
            'on'           => ['on', true],
            'yes'          => ['yes', true],
            'false'        => [false, false],
            'string false' => ['false', false],
            'off'          => ['off', false],
            'zero'         => ['0', false],
            'unrecognized' => ['disabled', false],
        ];
    }

    #[DataProvider('switchValues')]
    public function testFetchSetting($value, bool $enabled): void
    {
        $reader = new RecordingBinaryUrlReader(['fetch' => $value]);
        try {
            $reader->read('data', 'https://files.example.test/a.png');
            $this->assertTrue($enabled, 'The URL was read while the setting is off');
        } catch (BadRequestException $ex) {
            $this->assertFalse($enabled, $ex->getMessage());
            $this->assertStringContainsString('DF_DB_BINARY_URL_FETCH', $ex->getMessage());
            $this->assertSame([], $reader->requests);
        }
    }

    public static function otherSchemes(): array
    {
        return [['ftp://files.example.test/a.png'], ['file:///tmp/a.png'], ['gopher://files.example.test/']];
    }

    #[DataProvider('otherSchemes')]
    public function testOnlyHttpAndHttpsUrlsAreRead(string $url): void
    {
        $reader = new RecordingBinaryUrlReader();
        $this->expectExceptionObject(
            new BadRequestException("Field 'data' takes base64-encoded content or an http or https URL.")
        );
        $reader->read('data', $url);
    }

    public static function hostsOutsidePublicRanges(): array
    {
        return [
            'loopback address'         => ['http://127.0.0.1/a.png'],
            'loopback short form'      => ['http://127.1/a.png'],
            'loopback by name'         => ['http://localhost/a.png'],
            'IPv6 loopback'            => ['http://[::1]/a.png'],
            'private address and port' => ['http://10.0.0.5:8080/a.png'],
            'link-local address'       => ['http://169.254.0.10/a.png'],
            'IPv4-translated address'  => ['http://[::ffff:0:7f00:1]/a.png'],
            'local-use NAT64 address'  => ['http://[64:ff9b:1::7f00:1]/a.png'],
            'site-local address'       => ['http://[fec0::1]/a.png'],
            'name on a private net'    => ['http://files.internal.test/a.png'],
            'name with mixed results'  => ['http://mixed.example.test/a.png'],
            'name that does not exist' => ['http://unknown.example.test/a.png'],
        ];
    }

    #[DataProvider('hostsOutsidePublicRanges')]
    public function testHostsOutsidePublicRangesAreRefused(string $url): void
    {
        $reader = new RecordingBinaryUrlReader();
        try {
            $reader->read('data', $url);
            $this->fail('The URL was read');
        } catch (BadRequestException $ex) {
            $this->assertStringContainsString('must be on a public host', $ex->getMessage());
            $this->assertStringContainsString('DF_OUTBOUND_ALLOWED_HOSTS', $ex->getMessage());
        }
        $this->assertSame([], $reader->requests);
    }

    public function testPublicHostIsRequestedAtItsCheckedAddresses(): void
    {
        $reader = new RecordingBinaryUrlReader();
        $this->assertSame('MARKER', $reader->read('data', 'HTTPS://Files.Example.Test./a.png?size=2#top'));
        $this->assertSame(
            [[
                'https://files.example.test/a.png?size=2',
                'files.example.test',
                443,
                ['93.184.215.14', '2606:4700::1111'],
            ]],
            $reader->requests
        );
    }

    public function testListedHosts(): void
    {
        $this->listHosts('10.0.0.5,files.internal.test,fd00::/64,metadata.internal.test');
        $reader = new RecordingBinaryUrlReader();
        $reader->read('data', 'http://files.internal.test/a.png');
        $reader->read('data', 'http://10.0.0.5:8080/a.png');
        $reader->read('data', 'http://[fd00::1]/a.png');
        $reader->read('data', 'http://alias.internal.test/a.png');
        $this->assertSame(
            [
                ['http://files.internal.test/a.png', 'files.internal.test', 80, ['10.0.0.5']],
                ['http://10.0.0.5:8080/a.png', '10.0.0.5', 8080, ['10.0.0.5']],
                ['http://[fd00::1]/a.png', '[fd00::1]', 80, ['fd00::1']],
                ['http://alias.internal.test/a.png', 'alias.internal.test', 80, ['10.0.0.5']],
            ],
            $reader->requests
        );

        $unlisted = ['http://127.0.0.1/a.png', 'http://[fd00:0:0:1::1]/a.png', 'http://metadata.internal.test/a.png'];
        foreach ($unlisted as $url) {
            try {
                $reader->read('data', $url);
                $this->fail("$url was read");
            } catch (BadRequestException $ex) {
                $this->assertStringContainsString('must be on a public host', $ex->getMessage());
            }
        }
        $this->assertCount(4, $reader->requests);
    }

    public function testListedNameThatDoesNotResolve(): void
    {
        $this->listHosts('unknown.example.test');
        $reader = new RecordingBinaryUrlReader();
        $this->expectExceptionObject(
            new BadRequestException("The host of the URL for field 'data' could not be resolved.")
        );
        $reader->read('data', 'http://unknown.example.test/a.png');
    }

    public function testContentIsReadFromTheCheckedAddress(): void
    {
        $this->listHosts('files.example.test');
        $reader = new LocalBinaryUrlReader();
        $this->assertSame('MARKER', $reader->read('data', $this->serverUrl('/marker')));
    }

    public function testRedirectsAreFollowedAndChecked(): void
    {
        $this->listHosts('files.example.test');
        $reader = new LocalBinaryUrlReader();
        $this->assertSame('MARKER', $reader->read('data', $this->serverUrl('/to-marker')));

        try {
            $reader->read('data', $this->serverUrl('/to-other-host'));
            $this->fail('The redirect location was read');
        } catch (BadRequestException $ex) {
            $this->assertStringContainsString('must be on a public host', $ex->getMessage());
        }

        $this->expectExceptionMessage("The URL for field 'data' redirects more than 5 times.");
        $reader->read('data', $this->serverUrl('/loop'));
    }

    public function testErrorStatus(): void
    {
        $this->listHosts('files.example.test');
        $reader = new LocalBinaryUrlReader();
        $this->expectExceptionMessage("The URL for field 'data' returned HTTP status 404.");
        $reader->read('data', $this->serverUrl('/none'));
    }

    public function testContentLargerThanMaxSize(): void
    {
        $this->listHosts('files.example.test');
        $reader = new LocalBinaryUrlReader(['max_size' => 4]);
        $this->expectExceptionMessage(
            "The content at the URL for field 'data' is larger than 4 bytes (DF_DB_BINARY_URL_MAX_SIZE)."
        );
        $reader->read('data', $this->serverUrl('/marker'));
    }
}

/**
 * Resolves test host names from a fixed table and records each request without sending it.
 */
class RecordingBinaryUrlReader extends BinaryUrlReader
{
    public array $requests = [];

    protected function resolve(string $host): array
    {
        $names = [
            'files.example.test'     => ['93.184.215.14', '2606:4700::1111'],
            'files.internal.test'    => ['10.0.0.5'],
            'alias.internal.test'    => ['10.0.0.5'],
            'metadata.internal.test' => ['169.254.169.254'],
            'mixed.example.test'     => ['93.184.215.14', '10.0.0.5'],
            'localhost'              => ['127.0.0.1'],
        ];

        return $names[$host] ?? (filter_var($host, FILTER_VALIDATE_IP) ? [$host] : parent::resolve($host));
    }

    protected function request(string $field, string $url, string $host, int $port, array $addresses): array
    {
        $this->requests[] = [$url, $host, $port, $addresses];

        return [200, 'MARKER', null];
    }
}

/**
 * Resolves files.example.test to 127.0.0.1, where the test web server listens.
 */
class LocalBinaryUrlReader extends BinaryUrlReader
{
    protected function resolve(string $host): array
    {
        return ('files.example.test' === $host) ? ['127.0.0.1'] : parent::resolve($host);
    }
}
