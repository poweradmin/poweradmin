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

namespace Poweradmin\Domain\Service;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Exception;
use PDOException;
use Poweradmin\Application\Service\MailService;
use Poweradmin\Application\Service\EmailTemplateService;
use Poweradmin\Domain\Model\UserMfa;
use Poweradmin\Domain\Repository\UserMfaRepositoryInterface;
use Poweradmin\Infrastructure\Configuration\ConfigurationManager;
use PragmaRX\Google2FA\Exceptions\IncompatibleWithGoogleAuthenticatorException;
use PragmaRX\Google2FA\Exceptions\InvalidCharactersException;
use PragmaRX\Google2FA\Exceptions\SecretKeyTooShortException;
use PragmaRX\Google2FA\Google2FA;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Twig\Error\LoaderError;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;

class MfaService
{
    // Wrong second-factor guesses tolerated before verification is refused, and
    // how long it stays refused. Without this a caller holding the password can
    // walk the whole six-digit space while one code is live.
    private const MAX_VERIFY_ATTEMPTS = 5;
    private const VERIFY_LOCKOUT_SECONDS = 900;

    private Google2FA $google2fa;
    private UserMfaRepositoryInterface $userMfaRepository;
    private ConfigurationManager $configManager;
    private MailService $mailService;
    private EmailTemplateService $templateService;
    private LoggerInterface $logger;
    private ?UserTimezoneService $userTimezoneService;

    /**
     * MfaService constructor
     */
    public function __construct(
        UserMfaRepositoryInterface $userMfaRepository,
        ConfigurationManager $configManager,
        MailService $mailService,
        ?LoggerInterface $logger = null,
        ?UserTimezoneService $userTimezoneService = null
    ) {
        $this->google2fa = new Google2FA();
        $this->userMfaRepository = $userMfaRepository;
        $this->configManager = $configManager;
        $this->mailService = $mailService;
        $this->templateService = new EmailTemplateService($configManager);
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
     * @param int $length Length of the secret key in bytes (16 is standard)
     * @return string Base32-encoded secret key
     * @throws IncompatibleWithGoogleAuthenticatorException
     * @throws InvalidCharactersException
     * @throws SecretKeyTooShortException
     */
    public function generateSecretKey(int $length = 16): string
    {
        // Use Google2FA's built-in method which generates a Base32-encoded secret
        $secret = $this->google2fa->generateSecretKey($length);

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
    public function isValidTotpSecret(?string $secret): bool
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
            $codeLength = (int)$this->configManager->get('security', 'mfa.recovery_code_length', 10);

            // Convert length from character length to byte length (divide by 2 since hex encoding doubles length)
            $byteLength = (int)ceil($codeLength / 2);

            $userMfa->generateRecoveryCodes($codeCount, $byteLength);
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
     * Verify a TOTP code, email code, or recovery code for a user
     *
     * @param int $userId The user ID
     * @param string $code The verification code to check
     * @return bool True if the code is valid, false otherwise
     */
    public function verifyCode(int $userId, string $code): bool
    {
        // A recovery code is the documented way back into a locked account, so it is
        // checked before the gate; 10 random characters need no brute-force ceiling.
        if ($this->consumeRecoveryCode($userId, $code)) {
            $this->recordVerificationOutcome($userId, true);
            return true;
        }

        // Count first: parallel guesses must not all read the same failure total.
        if (!$this->userMfaRepository->reserveVerificationAttempt($userId, self::MAX_VERIFY_ATTEMPTS, self::VERIFY_LOCKOUT_SECONDS)) {
            $this->logger->warning('Verification refused - too many failed attempts for user ID: {userId}', ['userId' => $userId]);
            return false;
        }

        $isValid = $this->checkCode($userId, $code);
        if ($isValid) {
            $this->recordVerificationOutcome($userId, true);
        }

        return $isValid;
    }

    /**
     * Whether verification is currently refused for this user because the
     * failed-attempt ceiling was reached.
     */
    private function isVerificationLocked(int $userId): bool
    {
        $userMfa = $this->userMfaRepository->findByUserId($userId);

        if (!$userMfa) {
            return false;
        }

        return (int)($userMfa->getVerificationDataAsArray()['locked_until'] ?? 0) > time();
    }

    /**
     * Clear the failure count and lockout after a successful verification.
     *
     * Re-reads the record because checkCode() saves its own changes (recovery
     * code consumed, code marked used); writing a stale copy would undo them.
     */
    private function recordVerificationOutcome(int $userId, bool $isValid): void
    {
        if (!$isValid) {
            return;
        }

        $userMfa = $this->userMfaRepository->findByUserId($userId);
        $metadata = $userMfa ? $userMfa->getVerificationDataAsArray() : [];

        // Nothing accrued, so skip the write a clean verification would add.
        if (empty($metadata['failed_attempts']) && empty($metadata['locked_until'])) {
            return;
        }

        // A whole-row save would not persist this for an app row, see DbUserMfaRepository::update().
        $this->userMfaRepository->clearVerificationFailures($userId);
    }

    /**
     * Consume the supplied code if it is one of the user's recovery codes.
     */
    private function consumeRecoveryCode(int $userId, string $code): bool
    {
        $userMfa = $this->userMfaRepository->findByUserId($userId);

        if (!$userMfa || !$userMfa->getSecret()) {
            return false;
        }

        if (!$userMfa->validateRecoveryCode($code)) {
            return false;
        }

        $this->logger->info('Valid recovery code used by user ID: {userId}', ['userId' => $userId]);
        // Recovery code is removed from the list in validateRecoveryCode
        $this->userMfaRepository->save($userMfa);

        return true;
    }

    private function checkCode(int $userId, string $code): bool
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

        // For email type, verify with direct comparison
        if ($mfaType === UserMfa::TYPE_EMAIL) {
            // Check if mail service is enabled before proceeding with email verification
            if (!$this->configManager->get('mail', 'enabled', false)) {
                $this->logger->warning('Email verification attempted but mail service is disabled for user ID: {userId}', ['userId' => $userId]);
                // Only proceed to recovery code check, which was already done above, or TOTP below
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

                // Constant-time, and cast because getSecret() is nullable even though
                // the guard above means null cannot reach here.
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

            // A code is accepted once: only a time step newer than the last accepted one passes,
            // and the step is claimed atomically so parallel requests cannot both use it.
            for ($attempt = 0; $attempt < 3; $attempt++) {
                if ($attempt > 0) {
                    $userMfa = $this->userMfaRepository->findByUserId($userId);
                    if (!$userMfa || !$userMfa->getSecret()) {
                        return false;
                    }
                    $secret = $userMfa->getSecret();
                }

                $storedData = $userMfa->getVerificationData();
                $metadata = $userMfa->getVerificationDataAsArray();
                // 0 rather than null: the library returns a bare true, not the step, for null.
                $lastStep = (int)($metadata['totp_step'] ?? 0);
                // A step from the future means the clock was ahead once; ignoring it avoids a lockout.
                $now = $this->google2fa->getTimestamp();
                if ($lastStep > $now + $window) {
                    $lastStep = 0;
                }

                $step = $this->google2fa->verifyKeyNewer($secret, $code, $lastStep, $window, $now);
                if (!is_int($step)) {
                    $this->logger->debug('Invalid or already used TOTP code for user ID: {userId}', ['userId' => $userId]);
                    return false;
                }

                $metadata['totp_step'] = (int)$step;
                if ($this->userMfaRepository->claimAppVerificationData($userMfa->getId(), $storedData, json_encode($metadata))) {
                    $this->logger->debug('Valid TOTP code for user ID: {userId}', ['userId' => $userId]);
                    return true;
                }
            }

            $this->logger->debug('TOTP step claim lost for user ID: {userId}', ['userId' => $userId]);
            return false;
        } catch (Exception $e) {
            $this->logger->error('TOTP verification error: {error}', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Generate a QR code SVG for MFA setup
     */
    public function generateQrCodeSvg(string $email, string $secret): string
    {
        // Get the application name from configuration to use as the issuer
        $appName = $this->configManager->get('interface', 'title', 'Poweradmin');

        // Let's not modify the secret at all - use it exactly as provided
        // This ensures compatibility with what the verification expects

        // Generate the otpauth URL using the Google2FA library
        $qrCodeUrl = $this->google2fa->getQRCodeUrl($appName, $email, $secret);

        // Make sure the issuer parameter is included in the URL - this is critical for compatibility
        if (strpos($qrCodeUrl, 'issuer=') === false) {
            $qrCodeUrl .= (strpos($qrCodeUrl, '?') !== false ? '&' : '?') . 'issuer=' . urlencode($appName);
        }

        // Log for audit
        $this->logger->info('Generated QR code for user with email: {email}', ['email' => $email]);

        // Create a QR code renderer with increased size for better scanability
        $renderer = new ImageRenderer(
            new RendererStyle(240), // Increased size from 200 to 240
            new SvgImageBackEnd()
        );

        $writer = new Writer($renderer);
        return $writer->writeString($qrCodeUrl);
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
     * @throws LoaderError
     * @throws RuntimeError
     * @throws SyntaxError
     */
    public function sendEmailVerificationCode(int $userId, string $email): string
    {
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
        if (
            method_exists($this->mailService, 'isMailConfigurationValid') &&
            !$this->mailService->isMailConfigurationValid()
        ) {
            $this->logger->warning('Email verification attempted but mail configuration is invalid for user ID: {userId}', ['userId' => $userId]);
            throw new RuntimeException('Email verification is not available because mail service is misconfigured or mail server is unreachable.');
        }

        $userMfa = $this->getUserMfa($userId);

        // Generate a verification code
        $verificationCode = $this->generateEmailVerificationCode();

        // Add expiration timestamp (10 minutes from now)
        $expiresAt = time() + 600; // 10 minutes

        // Carry the attempt counters across regeneration, otherwise requesting a
        // fresh code would clear the lockout and hand back unlimited guesses.
        $previous = $userMfa->getVerificationDataAsArray();

        $verificationMeta = json_encode([
            'code' => $verificationCode,
            'generated_at' => time(),
            'expires_at' => $expiresAt,
            'used' => false,
            'failed_attempts' => (int)($previous['failed_attempts'] ?? 0),
            'locked_until' => (int)($previous['locked_until'] ?? 0),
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

        $templates = $this->templateService->renderMfaVerificationEmail($verificationCode, $expiresAt, $timezone);

        $this->mailService->sendMail($email, $templates['subject'], $templates['html'], $templates['text']);

        return $verificationCode;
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
     */
    public function refreshEmailVerificationCodeIfNeeded(int $userId, string $email): ?string
    {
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
        if (
            method_exists($this->mailService, 'isMailConfigurationValid') &&
            !$this->mailService->isMailConfigurationValid()
        ) {
            $this->logger->warning('Email verification refresh attempted but mail configuration is invalid for user ID: {userId}', ['userId' => $userId]);
            throw new RuntimeException('Email verification is not available because mail service is misconfigured or mail server is unreachable.');
        }

        $userMfa = $this->getUserMfa($userId);

        // Only proceed if this is email-based MFA
        if ($userMfa->getType() !== UserMfa::TYPE_EMAIL) {
            return null;
        }

        // While locked, sending a replacement would mail the account owner on
        // every refused attempt without letting the caller verify anyway.
        if ($this->isVerificationLocked($userId)) {
            return null;
        }

        // Check if we have metadata
        $metadataJson = $userMfa->getVerificationData();
        $needsRefresh = true;

        if (!empty($metadataJson)) {
            try {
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
            } catch (Exception $e) {
                $this->logger->error('Error checking verification code status: {error}', ['error' => $e->getMessage()]);
                $needsRefresh = true;
            }
        }

        if ($needsRefresh) {
            $this->logger->debug('Generating new email verification code for user {userId}', ['userId' => $userId]);
            try {
                return $this->sendEmailVerificationCode($userId, $email);
            } catch (Exception $e) {
                $this->logger->error('Failed to send verification code: {error}', ['error' => $e->getMessage()]);
                return null;
            }
        }

        return null;
    }

    /**
     * Check if MFA is enforced for a user
     *
     * This checks:
     * 1. Global mfa.enabled setting (MFA feature must be available)
     * 2. Global mfa.enforced setting (enforcement must be enabled)
     * 3. User or group has user_enforce_mfa permission
     *
     * @param int $userId The user ID
     * @param object $db Database connection for permission check
     * @return bool True if MFA is enforced for this user
     */
    public function isMfaEnforced(int $userId, object $db): bool
    {
        // Check if MFA feature is enabled
        if (!$this->configManager->get('security', 'mfa.enabled', false)) {
            return false;
        }

        // Check if MFA enforcement is enabled globally
        if (!$this->configManager->get('security', 'mfa.enforced', false)) {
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
                    AND perm_items.name = 'user_enforce_mfa'

                UNION

                SELECT pi.name AS permission
                FROM user_group_members ugm
                INNER JOIN user_groups ug ON ugm.group_id = ug.id
                INNER JOIN perm_templ pt ON ug.perm_templ = pt.id
                INNER JOIN perm_templ_items pti ON pt.id = pti.templ_id
                INNER JOIN perm_items pi ON pti.perm_id = pi.id
                WHERE ugm.user_id = ?
                    AND pi.name = 'user_enforce_mfa'
            ");
            $query->execute([$userId, $userId]);
            $result = $query->fetch();

            return $result !== false;
        } catch (\PDOException $e) {
            // Reporting "not enforced" here would let an enforced user skip the MFA setup redirect.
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
     * @return bool True if MFA setup is required
     */
    public function isMfaSetupRequired(int $userId, object $db): bool
    {
        // Check if MFA is enforced for this user
        if (!$this->isMfaEnforced($userId, $db)) {
            return false;
        }

        // Check if user already has MFA enabled
        return !$this->isMfaEnabled($userId);
    }

    /**
     * Check if MFA is enabled for a user
     */
    public function isMfaEnabled(int $userId): bool
    {
        try {
            $userMfa = $this->userMfaRepository->findByUserId($userId);
            return $userMfa && $userMfa->isEnabled();
        } catch (PDOException $e) {
            // Assuming "disabled" here would let a login skip the second factor on a database error.
            $this->logger->error('MFA check failed: {error}', ['error' => $e->getMessage()]);
            throw $e;
        }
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
     * Generate new recovery codes for a user
     */
    public function regenerateRecoveryCodes(int $userId): array
    {
        $userMfa = $this->getUserMfa($userId);

        // Get configuration values for recovery codes
        $codeCount = (int)$this->configManager->get('security', 'mfa.recovery_codes', 8);
        $codeLength = (int)$this->configManager->get('security', 'mfa.recovery_code_length', 10);

        // Convert length from character length to byte length (divide by 2 since hex encoding doubles length)
        $byteLength = (int)ceil($codeLength / 2);

        // Generate codes with the configured parameters
        $codes = $userMfa->generateRecoveryCodes($codeCount, $byteLength);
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
