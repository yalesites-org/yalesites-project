<?php

namespace Drupal\Tests\ys_core\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\User;

/**
 * Tests who can reach the Add user (local account) route.
 *
 * Both site_admin and platform_admin hold `administer users`, so without a
 * platform-admin gate a site admin can create a local account with no CAS link
 * and so no MFA (yalesites-org/YaleSites-Internal#2515). The menu link was
 * already hidden from them; the route was not.
 *
 * @group ys_core
 * @group yalesites
 */
class UserAdminCreateRouteAccessTest extends YsKernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'ys_core'];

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
    // Reserve uid 1 so later accounts are ordinary.
    User::create(['name' => 'one', 'status' => 1])->save();
  }

  /**
   * Checks route access for an account through the access manager.
   */
  protected function canReach(AccountInterface $account): bool {
    return $this->container->get('access_manager')
      ->checkNamedRoute('user.admin_create', [], $account);
  }

  /**
   * A site admin holds `administer users` and still cannot add a local user.
   */
  public function testUserAdminWithoutPlatformPermissionIsDenied(): void {
    $account = $this->createUser(['administer users']);

    $this->assertFalse($this->canReach($account));
  }

  /**
   * A platform admin keeps the ability to add a local account.
   */
  public function testPlatformAdminIsAllowed(): void {
    $account = $this->createUser([
      'administer users',
      'administer platform admin settings',
    ]);

    $this->assertTrue($this->canReach($account));
  }

}
