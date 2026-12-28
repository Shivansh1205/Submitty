<?php

namespace tests\app\controllers\admin;

use app\models\User;
use app\libraries\Core;
use tests\BaseUnitTest;
use app\libraries\response\WebResponse;
use app\controllers\admin\LateController;

class LateControllerTester extends BaseUnitTest {
   /** @var LateController */
    protected $controller;

    /** @var Core */
    protected $core;

    /** @var User */
    protected $user;

    public function setUp(): void {
        parent::setUp();

        $this->core = $this->createMockCore([], [], [
            'getUsersWithLateDays'  => [],
            'getAllUsers'           => [],
        ]);

        $this->controller = new LateController($this->core);
    }

    public function testQueriesCalledinController() {
        $response = $this->controller->viewLateDays();

        $this->assertMethodCalled('getUsersWithLateDays');
        $this->assertMethodCalled('getAllUsers');
        $this->assertInstanceOf(WebResponse::class, $response);
    }

    public function tearDown(): void {
        $_POST = [];
        parent::tearDown();
    }

    public static function invalidExtensionDaysProvider(): array {
        return [
            'letters' => ['abc', 'Extensions must be a nonnegative integer'],
            'negative' => ['-3', 'Extensions must be a nonnegative integer'],
            'out of integer range' => ['2147483648', 'Extensions must be within the range of integer values'],
        ];
    }

    /**
     * @dataProvider invalidExtensionDaysProvider
     */
    public function testUpdateExtensionRejectsInvalidDays(string $days, string $expected_error): void {
        $core = $this->createMockCore([], [], [
            'getUsersById' => [$this->createMock(User::class)],
            'updateExtensions' => null,
        ]);
        $controller = new LateController($core);
        $_POST['g_id'] = 'hw1';
        $_POST['user_id'] = 'student';
        $_POST['late_days'] = $days;

        $response = $controller->updateExtension();

        $this->assertSame('fail', $response->json_response->json['status']);
        $this->assertSame($expected_error, $response->json_response->json['message']);
        $this->assertFalse($this->mocked_methods['updateExtensions']);
    }
}
