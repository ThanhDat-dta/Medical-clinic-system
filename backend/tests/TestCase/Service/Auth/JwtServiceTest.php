<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Auth;

use App\Service\Auth\JwtService;
use Cake\Core\Configure;
use Firebase\JWT\JWT;
use PHPUnit\Framework\TestCase;

class JwtServiceTest extends TestCase
{
    private mixed $previousJwtConfig;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousJwtConfig = Configure::read('Jwt');
        Configure::write('Jwt', [
            'secret' => 'unit-test-secret-not-for-production',
            'ttlMinutes' => 5,
            'algo' => 'HS256',
        ]);
    }

    protected function tearDown(): void
    {
        Configure::write('Jwt', $this->previousJwtConfig);
        parent::tearDown();
    }

    public function testIssuedAccessTokenCarriesUserRoleAndSessionId(): void
    {
        $service = new JwtService();
        $token = $service->issue(42, 'doctor', ['sid' => 7]);

        $this->assertSame([
            'sub' => 42,
            'role' => 'doctor',
            'sid' => 7,
        ], array_intersect_key($service->decode($token) ?? [], array_flip(['sub', 'role', 'sid'])));
    }

    public function testExpiredOrMalformedTokensAreRejected(): void
    {
        $service = new JwtService();

        $this->assertNull($service->decode('not-a-jwt'));
    }

    public function testSmallClockSkewIsToleratedButExpiredTokensRemainRejected(): void
    {
        $now = time();
        $previousTimestamp = JWT::$timestamp;
        $previousLeeway = JWT::$leeway;
        JWT::$timestamp = $now;

        try {
            $futureIssuedToken = JWT::encode([
                'sub' => 42,
                'role' => 'doctor',
                'iat' => $now + 5,
                'exp' => $now + 600,
            ], 'unit-test-secret-not-for-production', 'HS256');

            $this->assertSame(42, (new JwtService())->decode($futureIssuedToken)['sub']);

            JWT::$timestamp = $now + 16;
            $expiredToken = JWT::encode([
                'sub' => 42,
                'role' => 'doctor',
                'iat' => $now,
                'exp' => $now + 10,
            ], 'unit-test-secret-not-for-production', 'HS256');

            $this->assertNull((new JwtService())->decode($expiredToken));
            $this->assertSame($previousLeeway, JWT::$leeway);
        } finally {
            JWT::$timestamp = $previousTimestamp;
            JWT::$leeway = $previousLeeway;
        }
    }
}
