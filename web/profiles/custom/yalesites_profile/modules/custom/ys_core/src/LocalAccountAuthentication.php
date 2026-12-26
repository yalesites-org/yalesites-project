<?php

namespace Drupal\ys_core;

use Drupal\externalauth\AuthmapInterface;
use Drupal\user\UserAuthenticationInterface;
use Drupal\user\UserAuthInterface;
use Drupal\user\UserInterface;

/**
 * Refuses password sign-in for local accounts that are not platform-owned.
 *
 * Every YaleSites login should go through Yale CAS, which enforces MFA. CAS's
 * own prevent_normal_login setting only covers accounts linked to CAS, so an
 * account with a username and password and no CAS link could still sign in
 * without MFA (yalesites-org/YaleSites-Internal#2515).
 *
 * This decorates user.auth, like CAS does, so the refusal holds on every
 * password path (login form, user.login.http, HTTP Basic Auth) and not only
 * the form. It does not touch one-time login links, so `drush uli` still works
 * for platform support access.
 *
 * Platform-owned accounts are those PlatformAdminCheckerInterface says are
 * platform admins, which includes user 1.
 */
class LocalAccountAuthentication implements UserAuthInterface, UserAuthenticationInterface {

  /**
   * The authmap provider name CAS stores its links under.
   */
  const CAS_PROVIDER = 'cas';

  /**
   * Constructs a LocalAccountAuthentication object.
   *
   * @param \Drupal\user\UserAuthenticationInterface $inner
   *   The decorated user.auth service.
   * @param \Drupal\externalauth\AuthmapInterface $authmap
   *   The authmap, to tell whether an account is linked to CAS.
   * @param \Drupal\ys_core\PlatformAdminCheckerInterface $platformAdminChecker
   *   The platform's single definition of "platform admin".
   */
  public function __construct(
    protected UserAuthenticationInterface $inner,
    protected AuthmapInterface $authmap,
    protected PlatformAdminCheckerInterface $platformAdminChecker,
  ) {
  }

  /**
   * {@inheritdoc}
   *
   * Legacy entry point, kept because core's own service still implements it.
   */
  public function authenticate($username, #[\SensitiveParameter] $password) {
    $account = $this->lookupAccount($username);
    return $account && $this->authenticateAccount($account, $password) ? $account->id() : FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function lookupAccount($identifier): UserInterface|false {
    return $this->inner->lookupAccount($identifier);
  }

  /**
   * {@inheritdoc}
   */
  public function authenticateAccount(UserInterface $account, #[\SensitiveParameter] string $password): bool {
    // Refuse before the inner service runs, so no password check is made for
    // an account that cannot use one.
    if ($this->isLocalLoginBlocked($account)) {
      return FALSE;
    }
    return $this->inner->authenticateAccount($account, $password);
  }

  /**
   * Checks whether an account may not sign in with a password.
   *
   * @param \Drupal\user\UserInterface $account
   *   The account.
   *
   * @return bool
   *   TRUE for a saved account with no CAS link that is not a platform admin.
   */
  public function isLocalLoginBlocked(UserInterface $account): bool {
    if ($account->isNew()) {
      return FALSE;
    }
    if (!empty($this->authmap->get((int) $account->id(), self::CAS_PROVIDER))) {
      return FALSE;
    }
    return !$this->platformAdminChecker->isPlatformAdmin($account);
  }

}
