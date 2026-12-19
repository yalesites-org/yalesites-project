<?php

namespace Drupal\Tests\ys_core\Kernel;

use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\User;
use Drupal\ys_core\LocalAccountAuthentication;

/**
 * Tests the container wiring that keeps local accounts off password sign-in.
 *
 * The unit test builds LocalAccountAuthentication by hand, so it cannot tell
 * whether user.auth is actually decorated. This enables the modules the
 * decorator needs (YsCoreServiceProvider registers it only when
 * externalauth.authmap exists) and asserts the live behavior
 * (yalesites-org/YaleSites-Internal#2515).
 *
 * @group ys_core
 * @group yalesites
 */
class LocalAccountSignInTest extends YsKernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'externalauth',
    'cas',
    'ys_core',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installSchema('externalauth', ['authmap']);
    $this->installConfig(['cas']);
    // Reserve uid 1 so later accounts are ordinary.
    User::create(['name' => 'one', 'status' => 1])->save();
  }

  /**
   * Creates a saved account with a known password.
   */
  protected function accountWithPassword(array $permissions): User {
    $account = $this->createUser($permissions, NULL, FALSE, ['pass' => 'correct-password']);
    // Fetch it fresh so the stored (hashed) password is what is checked.
    return User::load($account->id());
  }

  /**
   * The user.auth service is the guard, wrapped around CAS's and core's.
   */
  public function testUserAuthIsGuarded(): void {
    $this->assertInstanceOf(LocalAccountAuthentication::class, $this->container->get('user.auth'));
  }

  /**
   * A local account with the right password still cannot sign in.
   */
  public function testLocalAccountCannotSignIn(): void {
    $account = $this->accountWithPassword([]);

    $this->assertFalse($this->container->get('user.auth')->authenticateAccount($account, 'correct-password'));
  }

  /**
   * A platform admin with a local account keeps password sign-in.
   */
  public function testPlatformAdminLocalAccountCanSignIn(): void {
    $account = $this->accountWithPassword(['administer platform admin settings']);

    $this->assertTrue($this->container->get('user.auth')->authenticateAccount($account, 'correct-password'));
  }

  /**
   * An account linked to CAS is not this guard's to refuse.
   */
  public function testCasLinkedAccountIsNotBlocked(): void {
    $account = $this->accountWithPassword([]);
    $this->container->get('externalauth.authmap')->save($account, 'cas', 'abc123');

    $guard = $this->container->get('ys_core.local_account_authentication');
    $this->assertFalse($guard->isLocalLoginBlocked($account));
  }

  /**
   * Emails carrying a one-time login link are not sent to a blocked account.
   *
   * @dataProvider loginLinkMailProvider
   */
  public function testLoginLinkMailIsSuppressedForLocalAccount(string $mail_id): void {
    $account = $this->accountWithPassword([]);
    $message = ['id' => $mail_id, 'params' => ['account' => $account], 'send' => TRUE];

    $this->container->get('module_handler')->alter('mail', $message);

    $this->assertFalse($message['send']);
  }

  /**
   * The same email is still sent to a platform admin.
   */
  public function testLoginLinkMailIsKeptForPlatformAdmin(): void {
    $account = $this->accountWithPassword(['administer platform admin settings']);
    $message = ['id' => 'user_password_reset', 'params' => ['account' => $account], 'send' => TRUE];

    $this->container->get('module_handler')->alter('mail', $message);

    $this->assertTrue($message['send']);
  }

  /**
   * The core mail ids that contain [user:one-time-login-url].
   */
  public static function loginLinkMailProvider(): array {
    return [
      'password reset' => ['user_password_reset'],
      'admin created' => ['user_register_admin_created'],
      'no approval required' => ['user_register_no_approval_required'],
      'status activated' => ['user_status_activated'],
    ];
  }

}
