<?php

/*  Poweradmin, a friendly web-based admin tool for PowerDNS.
 *  See <https://www.poweradmin.org> for more details.
 *
 *  Copyright 2007-2010 Rejo Zenger <rejo@zenger.nl>
 *  Copyright 2010-2026 Poweradmin Development Team
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU General Public License as published by
 *  the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU General Public License for more details.
 *
 *  You should have received a copy of the GNU General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

namespace Poweradmin\Domain\Service\Auth;

use Exception;
use PDOException;
use Poweradmin\Domain\Model\Permission;
use Poweradmin\Domain\Model\UserMfa;
use Poweradmin\Domain\Port\QrCodeRendererInterface;
use Poweradmin\Domain\Port\TotpInterface;
use Poweradmin\Domain\Port\MfaVerificationMailerInterface;
use Poweradmin\Domain\Repository\UserMfaRepositoryInterface;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Domain\Service\User\UserTimezoneService;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Poweradmin\Domain\Enum\AuthMethod;

/**
 * TOTP, email-code and recovery-code verification, MFA enrolment, QR code rendering and enforcement checks.
 */
class MfaService
{
    private TotpInterface $totp;
    private QrCodeRendererInterface $qrCodes;
    private UserMfaRepositoryInterface $userMfaRepository;
    private ConfigurationInterface $configManager;
    private MfaVerificationMailerInterface $mailer;
    private LoggerInterface $logger;
    private ?UserTimezoneService $userTimezoneService;

    /**
     * MfaService constructor
     */
    public function __construct(
        UserMfaRepositoryInterface $userMfaRepository,
        ConfigurationInterface $configManager,
        MfaVerificationMailerInterface $mailer,
        TotpInterface $totp,
        QrCodeRendererInterface $qrCodes,
        ?LoggerInterface $logger = null,
        ?UserTimezoneService $userTimezoneService = null
    ) {
        $this->totp = $totp;
        $this->qrCodes = $qrCodes;
        $this->userMfaRepository = $userMfaRepository;
        $this->configManager = $configManager;
        $this->mailer = $mailer;
        $this->logger = $logger ?? new NullLogger();
        $this->userTimezoneService = $userTimezoneService;
    }

    /**
     * Get the user MFA repository
     *
     * @return UserMfaRepositoryInterface
     */
    public function getUserMfaRepository(): UserMfaRepositoryInterface
    {
        return $this->userMfaRepository;
    }

    /**
     * Save a UserMfa object
     *
     * @param UserMfa $userMfa The UserMfa object to save
     * @return UserMfa The saved UserMfa object
     */
    public function saveUserMfa(UserMfa $userMfa): UserMfa
    {
        return $this->userMfaRepository->save($userMfa);
    }

    /**
     * Get user's MFA settings
     *
     * This method only retrieves the MFA settings and does not create a new record.
     *
     * @param int $userId User ID
     * @return UserMfa|null MFA settings or null if not found
     */
    public function getUserMfa(int $userId): ?UserMfa
    {
        try {
            return $this->userMfaRepository->findByUserId($userId);
        } catch (PDOException $e) {
            // If the table doesn't exist or there's another database error, log the error and return null
            $this->logger->error('getUserMfa failed: {error}', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Get or create MFA settings for a user
     *
     * This method will create a new MFA record if one doesn't exist.
     *
     * @param int $userId User ID
     * @return UserMfa|null MFA settings or null on error
     */
    public function getOrCreateUserMfa(int $userId): ?UserMfa
    {
        try {
            // First, attempt to find an existing record
            $userMfa = $this->userMfaRepository->findByUserId($userId);

            // If found, return it
            if ($userMfa) {
                return $userMfa;
            }

            // Double-check that the record still doesn't exist to avoid race conditions
            $userMfa = $this->userMfaRepository->findByUserId($userId);
            if ($userMfa) {
                return $userMfa;
            }

            // Create and save a new record
            $this->logger->info('Creating new MFA record for user {userId}', ['userId' => $userId]);
            $userMfa = UserMfa::create($userId);

            // The repository's save method will handle duplicate key errors by retrieving
            // the existing record if one was created in the meantime
            return $this->userMfaRepository->save($userMfa);
        } catch (PDOException $e) {
            // If the table doesn't exist or there's another database error, log the error and return null
            $this->logger->error('getOrCreateUserMfa failed: {error}', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Generate a new secret key for authenticator app-based MFA
     *
     * This method generates a proper Base32-encoded secret key
     * that is compatible with Google Authenticator, Microsoft Authenticator,
     * and other TOTP apps
     *
     * @param int $length Base32 characters; 32 is 160 bits, above the 112 bits NIST SP 800-63B asks for
     * @return string Base32-encoded secret key
     */
    public function generateSecretKey(int $length = 32): string
    {
        $secret = $this->totp->generateSecret($length);

        return $secret;
    }

    /**
     * Check if a secret key is valid for TOTP authentication
     *
     * This method checks if a secret key meets the requirements for
     * use with TOTP authenticator apps (proper Base32 encoding)
     *
     * @param string|null $secret The secret key to check
     * @return bool True if the secret is valid, false otherwise
     */
    public function isValidTotpSecret(#[\SensitiveParameter] ?string $secret): bool
    {
        if ($secret === null || empty($secret)) {
            return false;
        }

        // Check if the secret is Base32-encoded (A-Z and 2-7)
        return (bool)preg_match('/^[A-Z2-7]+$/', $secret);
    }

    /**
     * Generate a simple numeric verification code for email-based MFA
     *
     * @return string A 6-digit verification code
     */
    public function generateEmailVerificationCode(): string
    {
        // A second factor must not come from a predictable generator: mt_rand()
        // state is recoverable from codes an attacker mints on their own account.
        return (string)random_int(100000, 999999);
    }

    /**
     * Enable MFA for a user
     */
    public function enableMfa(int $userId, string $type = UserMfa::TYPE_APP): UserMfa
    {
        $userMfa = $this->getUserMfa($userId);

        if (!$userMfa->getSecret()) {
            $userMfa->setSecret($this->generateSecretKey());
        }

        $userMfa->setType($type);
        $userMfa->enable();

        // Generate recovery codes if they don't exist
        if (empty($userMfa->getRecoveryCodesAsArray())) {
            // Get configuration values for recovery codes
            $codeCount = (int)$this->configManager->get('security', 'mfa.recovery_codes', 10);
            $userMfa->generateRecoveryCodes($codeCount, $this->recoveryCodeBytes());
        }

        return $this->userMfaRepository->save($userMfa);
    }

    /**
     * Disable MFA for a user
     *
     * @param int $userId The user ID
     * @return UserMfa|null The updated MFA settings or null if not found
     */
    public function disableMfa(int $userId): ?UserMfa
    {
        $userMfa = $this->getUserMfa($userId);

        if (!$userMfa) {
            $this->logger->warning('Cannot disable MFA: No MFA record found for user {userId}', ['userId' => $userId]);
            return null;
        }

        $userMfa->disable();
        return $this->userMfaRepository->save($userMfa);
    }

    /**
     * Consume the supplied code if it is one of the user's recovery codes.
     *
     * Callers must apply the lockout gate first; a throttled account refuses recovery codes too.
     */
    public function consumeRecoveryCode(int $userId, #[\SensitiveParameter] string $code): bool
    {
        $userMfa = $this->userMfaRepository->findByUserId($userId);
        if (!$userMfa || !$userMfa->getSecret()) {
            return false;
        }

        $before = $userMfa->getRecoveryCodes();
        $valid = $userMfa->validateRecoveryCode($code);

        // A match is removed from the list and legacy plaintext entries are hashed in place
        if ($valid || $userMfa->getRecoveryCodes() !== $before) {
            $this->userMfaRepository->save($userMfa);
        }

        if ($valid) {
            $this->logger->info('Valid recovery code used by user ID: {userId}', ['userId' => $userId]);
        }

        return $valid;
    }

    /**
     * Verify a TOTP code, email code, or recovery code for a user
     *
     * @param int $userId The user ID
     * @param string $code The verification code to check
     * @return bool True if the code is valid, false otherwise
     */
    public function verifyCode(int $userId, #[\SensitiveParameter] string $code): bool
    {
        $userMfa = $this->userMfaRepository->findByUserId($userId);

        if (!$userMfa || !$userMfa->getSecret()) {
            $this->logger->debug('Verification failed - User not found or no secret');
            return false;
        }

        $mfaType = $userMfa->getType();
        $secret = $userMfa->getSecret();

        // For app-based authentication, verify the secret is in the correct format
        if ($mfaType === UserMfa::TYPE_APP && !$this->isValidTotpSecret($secret)) {
            $this->logger->warning('Invalid secret format for app-based authentication - not Base32 encoded');
            return false;
        }

        $this->logger->debug('Verifying code for user ID: {userId}, type: {type}', ['userId' => $userId, 'type' => $mfaType]);

        // Recovery codes are bcrypt hashes, so they are tried only after the cheap factor check fails
        if ($this->verifyFactorCode($userId, $userMfa, $mfaType, $code)) {
            return true;
        }

        return $this->consumeRecoveryCode($userId, $code);
    }

    /**
     * Check the TOTP or email code of the enrolled factor; recovery codes are not tried here.
     */
    private function verifyFactorCode(int $userId, UserMfa $userMfa, string $mfaType, #[\SensitiveParameter] string $code): bool
    {
        // For email type, verify with direct comparison
        if ($mfaType === UserMfa::TYPE_EMAIL) {
            // Check if mail service is enabled before proceeding with email verification
            if (!$this->configManager->get('security', 'mfa.email_enabled', true)) {
                // Withdrawn by the administrator: only recovery codes, tried by the caller, still pass
                $this->logger->warning('Email verification attempted but the email method is disabled for user ID: {userId}', ['userId' => $userId]);
            } elseif (!$this->configManager->get('mail', 'enabled', false)) {
                $this->logger->warning('Email verification attempted but mail service is disabled for user ID: {userId}', ['userId' => $userId]);
                // Fall through to the TOTP check; recovery codes are tried by the caller
                // Do not validate the email code if mail service is disabled
            } else {
                $storedSecret = $userMfa->getSecret();
                $metadataJson = $userMfa->getVerificationData();
                $metadata = null;

                // Check verification metadata if available
                if (!empty($metadataJson)) {
                    try {
                        $metadata = json_decode($metadataJson, true);

                        // Check if code has expired
                        if (isset($metadata['expires_at']) && $metadata['expires_at'] < time()) {
                            $this->logger->debug('Email code expired for user ID: {userId}', ['userId' => $userId]);
                            return false;
                        }

                        // Check if code was already used
                        if (isset($metadata['used']) && $metadata['used'] === true) {
                            $this->logger->debug('Email code already used for user ID: {userId}', ['userId' => $userId]);
                            return false;
                        }
                    } catch (Exception $e) {
                        $this->logger->error('Error processing metadata: {error}', ['error' => $e->getMessage()]);
                    }
                }

                // Verify the code (trim to handle potential whitespace)
                $isValid = hash_equals(trim((string) $storedSecret), trim($code));

                if ($isValid) {
                    $this->logger->debug('Valid email code for user ID: {userId}', ['userId' => $userId]);

                    // Mark the code as used
                    if ($metadata) {
                        $metadata['used'] = true;
                        $userMfa->setVerificationData($metadata);
                    }

                    // Update last used timestamp
                    $userMfa->updateLastUsed();
                    $this->userMfaRepository->save($userMfa);
                    return true;
                } else {
                    $this->logger->debug('Invalid email code for user ID: {userId}', ['userId' => $userId]);
                    return false;
                }
            }
        }

        // For app-based MFA, verify the TOTP code
        try {
            // Gently clean the verification code - just remove spaces
            $code = str_replace(' ', '', trim($code));

            // Let's use the secret directly as stored - any modification might break compatibility
            $secret = $userMfa->getSecret();

            // Allow for a window of 1 period before and after - 2 might be too permissive
            // This helps if device's clock is slightly out of sync (±30 seconds)
            $window = 1;

            $lastStep = $userMfa->getVerificationDataAsArray()['totp_step'] ?? null;
            $step = $this->totp->verifyNewer((string) $secret, $code, is_int($lastStep) ? $lastStep : null, $window);

            // Only the time step is stored, never the code; the claim is atomic so a replay in parallel loses
            $isValid = $step !== false && $this->userMfaRepository->claimTotpStep(
                $userMfa->getId(),
                $secret,
                $userMfa->getVerificationData(),
                (string) json_encode(['totp_step' => $step])
            );

            if ($isValid) {
                $this->logger->debug('Valid TOTP code for user ID: {userId}', ['userId' => $userId]);
            } elseif ($step !== false) {
                $this->logger->warning('Replayed TOTP code refused for user ID: {userId}', ['userId' => $userId]);
            } else {
                $this->logger->debug('Invalid TOTP code for user ID: {userId}', ['userId' => $userId]);
            }

            return $isValid;
        } catch (Exception $e) {
            $this->logger->error('TOTP verification error: {error}', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Burn the pending email code so it cannot be guessed any further.
     *
     * Called when a user trips the second-factor attempt limit: the lockout
     * window can be configured shorter than the code lifetime, and without this
     * the same code would still be live when the lockout lifts.
     */
    public function invalidatePendingEmailCode(int $userId): void
    {
        $userMfa = $this->userMfaRepository->findByUserId($userId);

        if (!$userMfa || $userMfa->getType() !== UserMfa::TYPE_EMAIL) {
            return;
        }

        $metadata = $userMfa->getVerificationDataAsArray();
        if ($metadata === []) {
            return;
        }

        $metadata['used'] = true;
        $userMfa->setVerificationData($metadata);
        $this->userMfaRepository->save($userMfa);

        $this->logger->warning('Pending email code invalidated after too many failed attempts for user ID: {userId}', ['userId' => $userId]);
    }

    /**
     * Generate a QR code SVG for MFA setup
     */
    public function generateQrCodeSvg(string $email, #[\SensitiveParameter] string $secret): string
    {
        // Get the application name from configuration to use as the issuer
        $appName = $this->configManager->get('interface', 'title', 'Poweradmin');

        // Let's not modify the secret at all - use it exactly as provided
        // This ensures compatibility with what the verification expects

        $qrCodeUrl = $this->totp->provisioningUri($appName, $email, $secret);

        // Log for audit
        $this->logger->info('Generated QR code for user with email: {email}', ['email' => $email]);

        return $this->qrCodes->renderSvg($qrCodeUrl);
    }

    /**
     * Send verification code via email for email-based MFA
     *
     * Generates a new verification code, saves it to the database, and sends it via email.
     * For email-based MFA, the secret field is used to store the most recent verification code.
     * The code is temporary and should be regenerated for each verification attempt.
     *
     * @param int $userId The user ID
     * @param string $email The email address to send the code to
     * @return string The generated verification code
     * @throws RuntimeException when mail is disabled, misconfigured, the address is empty or the code could not be sent
     */
    public function sendEmailVerificationCode(int $userId, string $email): string
    {
        if (!$this->configManager->get('security', 'mfa.email_enabled', true)) {
            $this->logger->warning('Email verification attempted but the email method is disabled for user ID: {userId}', ['userId' => $userId]);
            throw new RuntimeException('Email verification is not available because the email method is disabled.');
        }

        // Check if mail service is enabled
        if (!$this->configManager->get('mail', 'enabled', false)) {
            $this->logger->warning('Email verification attempted but mail service is disabled for user ID: {userId}', ['userId' => $userId]);
            throw new RuntimeException('Email verification is not available because mail service is disabled.');
        }

        // Check if email is empty
        if (empty($email)) {
            $this->logger->warning('Email verification attempted but email is empty for user ID: {userId}', ['userId' => $userId]);
            throw new RuntimeException('Email address is required for email verification.');
        }

        // Validate mail configuration before proceeding
        if (!$this->mailer->isMailConfigurationValid()) {
            $this->logger->warning('Email verification attempted but mail configuration is invalid for user ID: {userId}', ['userId' => $userId]);
            throw new RuntimeException('Email verification is not available because mail service is misconfigured or mail server is unreachable.');
        }

        $userMfa = $this->getUserMfa($userId);

        // Generate a verification code
        $verificationCode = $this->generateEmailVerificationCode();

        // Add expiration timestamp (10 minutes from now)
        $expiresAt = time() + 600; // 10 minutes

        // Store metadata about this verification code
        $verificationMeta = json_encode([
            'code' => $verificationCode,
            'generated_at' => time(),
            'expires_at' => $expiresAt,
            'used' => false
        ]);

        // Log the code generation but not the actual code for security
        $this->logger->debug('Generated verification code for user {userId}, expires at {expiresAt}', ['userId' => $userId, 'expiresAt' => date('Y-m-d H:i:s', $expiresAt)]);

        // Store the verification code and related metadata
        $userMfa->setSecret($verificationCode);
        $userMfa->setType(UserMfa::TYPE_EMAIL);

        // Store verification metadata in the verification_data field
        // This keeps it separate from recovery codes
        $userMfa->setVerificationDataRaw($verificationMeta);

        // Save to database
        $this->userMfaRepository->save($userMfa);

        // Log the action
        $this->logger->info('New email verification code generated for user {userId} - expires at {expiresAt}', ['userId' => $userId, 'expiresAt' => date('Y-m-d H:i:s', $expiresAt)]);

        $timezone = $this->userTimezoneService?->getEffectiveTimezone($userId);

        try {
            $sent = $this->mailer->sendVerificationCode($email, $verificationCode, $expiresAt, $timezone);
        } catch (Exception $e) {
            $this->logger->error('Sending the verification code to user {userId} failed: {error}', ['userId' => $userId, 'error' => $e->getMessage()]);
            $sent = false;
        }

        if (!$sent) {
            $this->spendUndeliveredCode($userId, $verificationCode);
            throw new RuntimeException('Could not send the verification code by email.');
        }

        return $verificationCode;
    }

    /**
     * Marks an undelivered email code used so the next attempt sends a new one. Works on a fresh
     * read and only while that code is still stored, so a write made during the send survives.
     */
    private function spendUndeliveredCode(int $userId, #[\SensitiveParameter] string $code): void
    {
        $current = $this->getUserMfa($userId);
        if ($current === null || !hash_equals($code, (string)$current->getSecret())) {
            return;
        }

        $metadata = $current->getVerificationDataAsArray();
        $metadata['used'] = true;
        $current->setVerificationDataRaw((string)json_encode($metadata));
        $this->userMfaRepository->save($current);
    }

    /**
     * Generates a new verification code if the existing one has expired
     *
     * This is useful for generating a new code when a user tries to log in again
     * after their previous code has expired.
     *
     * @param int $userId The user ID
     * @param string $email The user's email address
     * @return string|null The new code if generated, null otherwise
     * @throws RuntimeException when mail is unavailable or the code could not be sent
     */
    public function refreshEmailVerificationCodeIfNeeded(int $userId, string $email): ?string
    {
        if (!$this->configManager->get('security', 'mfa.email_enabled', true)) {
            $this->logger->warning('Email verification refresh attempted but the email method is disabled for user ID: {userId}', ['userId' => $userId]);
            throw new RuntimeException('Email verification is not available because the email method is disabled.');
        }

        // Check if mail service is enabled
        if (!$this->configManager->get('mail', 'enabled', false)) {
            $this->logger->warning('Email verification refresh attempted but mail service is disabled for user ID: {userId}', ['userId' => $userId]);
            throw new RuntimeException('Email verification is not available because mail service is disabled.');
        }

        // Check if email is empty
        if (empty($email)) {
            $this->logger->warning('Email verification refresh attempted but email is empty for user ID: {userId}', ['userId' => $userId]);
            throw new RuntimeException('Email address is required for email verification.');
        }

        // Validate mail configuration before proceeding
        if (!$this->mailer->isMailConfigurationValid()) {
            $this->logger->warning('Email verification refresh attempted but mail configuration is invalid for user ID: {userId}', ['userId' => $userId]);
            throw new RuntimeException('Email verification is not available because mail service is misconfigured or mail server is unreachable.');
        }

        $userMfa = $this->getUserMfa($userId);

        // Only proceed if this is email-based MFA
        if ($userMfa->getType() !== UserMfa::TYPE_EMAIL) {
            return null;
        }

        // Check if we have metadata
        $metadataJson = $userMfa->getVerificationData();
        $needsRefresh = true;

        if (!empty($metadataJson)) {
            // Malformed metadata decodes to null, which fails the isset check below
            // and refreshes the code - the same outcome as an expired one.
            $metadata = json_decode($metadataJson, true);

            // Check if code has expired or was used
            if (
                !isset($metadata['expires_at']) ||
                $metadata['expires_at'] < time() ||
                (isset($metadata['used']) && $metadata['used'] === true)
            ) {
                $needsRefresh = true;
            } else {
                // Code is still valid
                $needsRefresh = false;
            }
        }

        if ($needsRefresh) {
            $this->logger->debug('Generating new email verification code for user {userId}', ['userId' => $userId]);
            // A failed send is the caller's to report; null means a code is still pending
            return $this->sendEmailVerificationCode($userId, $email);
        }

        return null;
    }

    /**
     * Check if MFA is enforced for a user
     *
     * This checks:
     * 1. Global mfa.enabled setting (MFA feature must be available)
     * 2. Global mfa.enforced setting (enforcement must be enabled)
     * 3. mfa.skip_for_external_auth exemption for external IdP logins
     * 4. User or group has user_enforce_mfa permission
     *
     * @param int $userId The user ID
     * @param object $db Database connection for permission check
     * @param string|null $authMethod How the user authenticated (session auth_used value), null if unknown
     * @return bool True if MFA is enforced for this user
     */
    public function isMfaEnforced(int $userId, object $db, ?string $authMethod = null): bool
    {
        // Check if MFA feature is enabled
        if (!$this->configManager->get('security', 'mfa.enabled', false)) {
            return false;
        }

        // Check if MFA enforcement is enabled globally
        if (!$this->configManager->get('security', 'mfa.enforced', false)) {
            return false;
        }

        // External IdP logins may be exempt - the IdP is trusted to enforce MFA itself
        if (
            AuthMethod::fromDb($authMethod)->isExternal()
            && $this->configManager->get('security', 'mfa.skip_for_external_auth', false)
        ) {
            return false;
        }

        // Check if user has the user_enforce_mfa permission (from user template or group)
        return $this->userHasMfaEnforcementPermission($userId, $db);
    }

    /**
     * Check if user has the user_enforce_mfa permission
     *
     * This checks both direct user permissions and group permissions.
     *
     * @param int $userId The user ID
     * @param object $db Database connection
     * @return bool True if user has the permission
     */
    private function userHasMfaEnforcementPermission(int $userId, object $db): bool
    {
        try {
            $query = $db->prepare("
                SELECT perm_items.name AS permission
                FROM perm_templ_items
                INNER JOIN perm_items ON perm_items.id = perm_templ_items.perm_id
                INNER JOIN perm_templ ON perm_templ.id = perm_templ_items.templ_id
                INNER JOIN users ON perm_templ.id = users.perm_templ
                WHERE users.id = ?
                    AND perm_items.name = '" . Permission::PERM_USER_ENFORCE_MFA . "'

                UNION

                SELECT pi.name AS permission
                FROM user_group_members ugm
                INNER JOIN user_groups ug ON ugm.group_id = ug.id
                INNER JOIN perm_templ pt ON ug.perm_templ = pt.id
                INNER JOIN perm_templ_items pti ON pt.id = pti.templ_id
                INNER JOIN perm_items pi ON pti.perm_id = pi.id
                WHERE ugm.user_id = ?
                    AND pi.name = '" . Permission::PERM_USER_ENFORCE_MFA . "'
            ");
            $query->execute([$userId, $userId]);
            $result = $query->fetch();

            return $result !== false;
        } catch (\PDOException $e) {
            // Fail closed: reporting "not enforced" would let an enforced user skip MFA setup
            $this->logger->error('Error checking MFA enforcement permission: {error}', ['error' => $e->getMessage()]);
            throw $e;
        }
    }

    /**
     * Check if MFA setup is required for a user
     *
     * Returns true if MFA is enforced for the user but they haven't set it up yet.
     *
     * @param int $userId The user ID
     * @param object $db Database connection
     * @param string|null $authMethod How the user authenticated (session auth_used value), null if unknown
     * @return bool True if MFA setup is required
     */
    public function isMfaSetupRequired(int $userId, object $db, ?string $authMethod = null): bool
    {
        // Check if MFA is enforced for this user
        if (!$this->isMfaEnforced($userId, $db, $authMethod)) {
            return false;
        }

        // Check if user already has MFA enabled
        return !$this->isMfaEnabled($userId);
    }

    /**
     * Check if MFA is enabled for a user
     *
     * @throws PDOException when the state cannot be read: a login must stop rather than
     *                      skip a second factor it could not look up
     */
    public function isMfaEnabled(int $userId): bool
    {
        try {
            $userMfa = $this->userMfaRepository->findByUserId($userId);
            return $userMfa && $userMfa->isEnabled();
        } catch (PDOException $e) {
            $this->logger->error('MFA check failed: {error}', ['error' => $e->getMessage()]);
            throw $e;
        }
    }

    /**
     * The binding of the user's enabled enrolment, or null without one. A session verified
     * under one binding must be challenged again once the user enrols afresh.
     *
     * @throws PDOException when the state cannot be read
     */
    public function sessionBinding(int $userId): ?string
    {
        $userMfa = $this->userMfaRepository->findByUserId($userId);

        return $userMfa !== null && $userMfa->isEnabled() ? $userMfa->sessionBinding() : null;
    }

    /**
     * Get MFA type for a user
     */
    public function getMfaType(int $userId): ?string
    {
        try {
            $userMfa = $this->userMfaRepository->findByUserId($userId);
            return $userMfa ? $userMfa->getType() : null;
        } catch (PDOException $e) {
            // If the table doesn't exist or there's another database error, assume null
            $this->logger->error('getMfaType failed: {error}', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Get recovery codes for a user
     */
    public function getRecoveryCodes(int $userId): array
    {
        $userMfa = $this->userMfaRepository->findByUserId($userId);
        return $userMfa ? $userMfa->getRecoveryCodesAsArray() : [];
    }

    /**
     * Random bytes per recovery code. The setting counts hex characters; below the
     * default of 10 (40 bits) codes get guessable, so shorter values are raised.
     */
    private function recoveryCodeBytes(): int
    {
        $characters = max(10, (int)$this->configManager->get('security', 'mfa.recovery_code_length', 10));

        // bcrypt reads only 72 bytes (PHP 8.5 refuses longer input), so codes stay at 72 characters or fewer
        return min(36, (int)ceil($characters / 2));
    }

    /**
     * Generate new recovery codes for a user
     */
    public function regenerateRecoveryCodes(int $userId): array
    {
        $userMfa = $this->getUserMfa($userId);

        // Get configuration values for recovery codes
        $codeCount = (int)$this->configManager->get('security', 'mfa.recovery_codes', 8);
        $codes = $userMfa->generateRecoveryCodes($codeCount, $this->recoveryCodeBytes());
        $this->userMfaRepository->save($userMfa);

        return $codes;
    }

    /**
     * Update MFA secret for a user after successful verification
     *
     * For email-based MFA: Generates a new verification code for security
     * For app-based MFA: Preserves the existing secret (must not change or app codes won't work)
     *
     * @param int $userId The user ID
     * @param string|null $email User's email address (optional, for logging)
     * @return void
     */
    public function updateMfaSecretAfterLogin(int $userId, ?string $email = null): void
    {
        try {
            $userMfa = $this->getUserMfa($userId);

            if (!$userMfa || !$userMfa->isEnabled()) {
                $this->logger->debug('Cannot update MFA: User {userId} has no enabled MFA', ['userId' => $userId]);
                return;
            }

            $mfaType = $userMfa->getType();

            // We should ONLY update the secret for email-based MFA
            // For app-based MFA, the secret must remain the same or the authenticator app codes won't work!
            if ($mfaType === UserMfa::TYPE_EMAIL) {
                // Only for email-based MFA, generate a new verification code
                $newSecret = $this->generateEmailVerificationCode();
                $userMfa->setSecret($newSecret);
                $this->logger->debug('Generated new email verification code for user {userId}', ['userId' => $userId]);
            } else {
                // For app-based MFA, DO NOT change the secret
                $this->logger->debug('App-based MFA secret preserved for user {userId} - no changes made', ['userId' => $userId]);
            }

            // Save the updated user MFA data (for email-based) or just update last used timestamp
            $userMfa->updateLastUsed();
            $this->userMfaRepository->save($userMfa);
        } catch (Exception $e) {
            $this->logger->error('Error in MFA update: {error}', ['error' => $e->getMessage()]);
        }
    }
}
