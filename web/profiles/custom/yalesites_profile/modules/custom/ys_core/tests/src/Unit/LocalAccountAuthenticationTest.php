<?php

namespace Drupal\Tests\ys_core\Unit;

use Drupal\Core\Session\AccountInterface;
use Drupal\externalauth\AuthmapInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\user\UserAuthenticationInterface;
use Drupal\user\UserInterface;
use Drupal\ys_core\LocalAccountAuthentication;
use Drupal\ys_core\PlatformAdminCheckerInterface;

/**
 * Tests that password sign-in is refused for local, non-platform accounts.
 *
 * Every YaleSites login goes through Yale CAS, which enforces MFA. CAS's own
 * prevent_normal_login setting only covers accounts linked to CAS, so an
 * account with a username and password and no CAS link could still sign in
 * without MFA (yalesites-org/YaleSites-Internal#2515).
 *
 * @group ys_core
 * @coversDefaultClass \Drupal\ys_core\LocalAccountAuthentication
 */
class LocalAccountAuthenticationTest extends UnitTestCase {

  /**
   * A local account that is not a platform admin cannot sign in.
   *
   * The inner service must not even be asked, so a correct password is not
   * confirmed to someone probing for local accounts.
   *
   * @covers ::authenticateAccount
   */
  public function testLocalAccountIsRefused(): void {
    $inner = $this->createMock(UserAuthenticationInterface::class);
    $inner->expects($this->never())->method('authenticateAccount');

    $auth = $this->auth($inner, cas_name: FALSE, platform_admin: FALSE);

    $this->assertFalse($auth->authenticateAccount($this->account(5), 'pw'));
  }

  /**
   * An account linked to CAS is left to the inner service and CAS's own rule.
   *
   * @covers ::authenticateAccount
   */
  public function testCasLinkedAccountIsPassedThrough(): void {
    $account = $this->account(5);
    $inner = $this->createMock(UserAuthenticationInterface::class);
    $inner->expects($this->once())
      ->method('authenticateAccount')
      ->with($account, 'pw')
      ->willReturn(TRUE);

    $auth = $this->auth($inner, cas_name: 'abc123', platform_admin: FALSE);

    $this->assertTrue($auth->authenticateAccount($account, 'pw'));
  }

  /**
   * A platform admin with a local account keeps password sign-in.
   *
   * @covers ::authenticateAccount
   */
  public function testPlatformAdminLocalAccountIsPassedThrough(): void {
    $account = $this->account(5);
    $inner = $this->createMock(UserAuthenticationInterface::class);
    $inner->expects($this->once())
      ->method('authenticateAccount')
      ->willReturn(TRUE);

    $auth = $this->auth($inner, cas_name: FALSE, platform_admin: TRUE);

    $this->assertTrue($auth->authenticateAccount($account, 'pw'));
  }

  /**
   * User 1 is platform-owned and is never refused.
   *
   * The checker states user 1 itself, but the decision belongs to the checker,
   * so the guard must not bypass it with a uid check of its own.
   *
   * @covers ::isLocalLoginBlocked
   */
  public function testDecisionIsDelegatedToThePlatformAdminChecker(): void {
    $inner = $this->createMock(UserAuthenticationInterface::class);
    $account = $this->account(1);
    $checker = $this->createMock(PlatformAdminCheckerInterface::class);
    $checker->expects($this->once())
      ->method('isPlatformAdmin')
      ->with($account)
      ->willReturn(TRUE);
    $authmap = $this->createMock(AuthmapInterface::class);
    $authmap->method('get')->willReturn(FALSE);

    $auth = new LocalAccountAuthentication($inner, $authmap, $checker);

    $this->assertFalse($auth->isLocalLoginBlocked($account));
  }

  /**
   * A new, unsaved account is not judged, since it has no id to look up.
   *
   * @covers ::isLocalLoginBlocked
   */
  public function testNewAccountIsNotBlocked(): void {
    $account = $this->createMock(UserInterface::class);
    $account->method('isNew')->willReturn(TRUE);
    $auth = $this->auth($this->createMock(UserAuthenticationInterface::class), FALSE, FALSE);

    $this->assertFalse($auth->isLocalLoginBlocked($account));
  }

  /**
   * Account lookup is the inner service's, unchanged.
   *
   * @covers ::lookupAccount
   */
  public function testLookupIsDelegated(): void {
    $account = $this->account(5);
    $inner = $this->createMock(UserAuthenticationInterface::class);
    $inner->method('lookupAccount')->with('someone')->willReturn($account);

    $auth = $this->auth($inner, FALSE, FALSE);

    $this->assertSame($account, $auth->lookupAccount('someone'));
  }

  /**
   * Builds the guard around an inner service.
   */
  protected function auth(UserAuthenticationInterface $inner, string|bool $cas_name, bool $platform_admin): LocalAccountAuthentication {
    $authmap = $this->createMock(AuthmapInterface::class);
    $authmap->method('get')->with($this->anything(), 'cas')->willReturn($cas_name);
    $checker = $this->createMock(PlatformAdminCheckerInterface::class);
    $checker->method('isPlatformAdmin')->willReturn($platform_admin);

    return new LocalAccountAuthentication($inner, $authmap, $checker);
  }

  /**
   * Builds a saved user account with the given id.
   */
  protected function account(int $uid): UserInterface&AccountInterface {
    $account = $this->createMock(UserInterface::class);
    $account->method('id')->willReturn($uid);
    $account->method('isNew')->willReturn(FALSE);
    return $account;
  }

}
