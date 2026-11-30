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

namespace Poweradmin\Application\Service\Mail;

use Poweradmin\Domain\Utility\IpHelper;
use Exception;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Email;
use Twig\Error\LoaderError;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;

/**
 * Sends application email over the configured transport: PHP mail(), sendmail, SMTP or the log.
 */
class MailService
{
    private ConfigurationInterface $config;
    private LoggerInterface $logger;
    private EmailTemplateService $templateService;

    public function __construct(ConfigurationInterface $config, ?LoggerInterface $logger = null)
    {
        $this->config = $config;
        $this->logger = $logger ?? new NullLogger();
        $this->templateService = new EmailTemplateService($config);
    }

    /**
     * A copy that reports to the given logger, so a caller such as bin/poweradmin
     * mail:test can show the transport's errors instead of only the log.
     */
    public function withLogger(LoggerInterface $logger): self
    {
        $copy = clone $this;
        $copy->logger = $logger;
        return $copy;
    }

    /**
     * The transport sendMail() uses: smtp, sendmail or logger as configured, php for anything else
     */
    public function transport(): string
    {
        $configured = $this->config->get('mail', 'transport', 'php');

        return in_array($configured, ['smtp', 'sendmail', 'logger'], true) ? $configured : 'php';
    }

    /**
     * Send an email using the configured mail transport
     *
     * @param string $to Recipient email address
     * @param string $subject Email subject
     * @param string $body Email body (HTML)
     * @param string $plainBody Email body (plain text, optional)
     * @param array $headers Additional headers (optional)
     * @return bool True if email was sent successfully, false otherwise
     */
    public function sendMail(
        string $to,
        string $subject,
        string $body,
        string $plainBody = '',
        array $headers = []
    ): bool {
        // First, verify mail configuration is valid
        if (!$this->isMailConfigurationValid()) {
            $this->logger->warning('Mail sending failed: mail configuration is invalid or mail server is unreachable');
            return false;
        }

        // The sendmail and php transports write these values as raw header lines
        if ($this->hasLineBreak($to, $subject, $headers)) {
            $this->logger->warning('Mail sending refused: recipient, subject or header contains a line break');
            return false;
        }

        $transportType = $this->transport();

        // check if email is multipart and generate boundary
        if ($plainBody !== '') {
            $boundary = bin2hex(random_bytes(16));
        } else {
            $boundary = '';
        }

        try {
            switch ($transportType) {
                case 'smtp':
                    return $this->sendSmtp($to, $subject, $body, $plainBody, $headers, $boundary);
                case 'sendmail':
                    return $this->sendSendmail($to, $subject, $body, $plainBody, $headers, $boundary);
                case 'logger':
                    return $this->sendLogger($to, $subject, $body, $plainBody, $headers, $boundary);
                case 'php':
                default:
                    return $this->sendPhpMail($to, $subject, $body, $plainBody, $headers, $boundary);
            }
        } catch (Exception $e) {
            $this->logger->error('Mail sending failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * @param array<string, string> $headers
     */
    private function hasLineBreak(string $to, string $subject, array $headers): bool
    {
        $values = [$to, $subject];
        foreach ($headers as $name => $value) {
            $values[] = (string)$name;
            $values[] = (string)$value;
        }
        foreach ($values as $value) {
            if (strpbrk($value, "\r\n") !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Send a new account email with login credentials
     *
     * @param string $to Recipient email address
     * @param string $username User's username
     * @param string $password User's password
     * @param string $fullname User's full name (optional)
     * @return bool True if email was sent successfully, false otherwise
     * @throws LoaderError
     * @throws RuntimeError
     * @throws SyntaxError
     */
    public function sendNewAccountEmail(
        string $to,
        string $username,
        #[\SensitiveParameter] string $password,
        string $fullname = ''
    ): bool {
        $templates = $this->templateService->renderNewAccountEmail($username, $password, $fullname);

        return $this->sendMail($to, $templates['subject'], $templates['html'], $templates['text']);
    }

    /**
     * Send mail via PHP mail() function
     */
    private function sendPhpMail(
        string $to,
        string $subject,
        string $body,
        string $plainBody,
        array $headers,
        string $boundary
    ): bool {
        $fromEmail = $this->config->get('mail', 'from', 'poweradmin@example.com');
        $fromName = $this->config->get('mail', 'from_name', '');

        // Set up email headers
        $mailHeaders = $this->getBaseHeaders($fromEmail, $fromName, $boundary);
        $mailHeaders = array_merge($mailHeaders, $headers);

        // Convert headers array to string
        $headersStr = '';
        foreach ($mailHeaders as $name => $value) {
            $headersStr .= "$name: $value\r\n";
        }

        // Create message body (multipart if we have plain text version)
        $messageBody = $this->getMessageBody($body, $plainBody, $boundary);

        // add "Return-Path" to Header
        $returnPath = "-f" . $this->config->get('mail', 'return_path', 'poweradmin@example.com');

        error_clear_last();
        if (mail($to, $subject, $messageBody, $headersStr, $returnPath)) {
            return true;
        }
        $error = error_get_last();
        $this->logger->error('PHP mail() failed' . ($error !== null ? ': ' . $error['message'] : ''));
        return false;
    }

    /**
     * Send mail via Sendmail
     */
    private function sendSendmail(
        string $to,
        string $subject,
        string $body,
        string $plainBody,
        array $headers,
        string $boundary
    ): bool {
        $fromEmail = $this->config->get('mail', 'from', 'poweradmin@example.com');
        $fromName = $this->config->get('mail', 'from_name', '');
        $sendmailPath = $this->config->get('mail', 'sendmail_path', '/usr/sbin/sendmail -t -i');

        // Set up email headers
        $mailHeaders = $this->getBaseHeaders($fromEmail, $fromName, $boundary);
        $mailHeaders = array_merge($mailHeaders, $headers);

        try {
            // Open sendmail process - sanitize the path
            $sanitizedSendmailPath = escapeshellcmd($sendmailPath);
            $sendmail = popen($sanitizedSendmailPath, 'w');
            if (!$sendmail) {
                throw new Exception("Failed to open sendmail process: $sanitizedSendmailPath");
            }

            // Write headers
            fputs($sendmail, "To: $to\r\n");
            fputs($sendmail, "Subject: $subject\r\n");
            foreach ($mailHeaders as $name => $value) {
                fputs($sendmail, "$name: $value\r\n");
            }
            fputs($sendmail, "\r\n");

            // Write message body
            fputs($sendmail, $this->getMessageBody($body, $plainBody, $boundary));

            // Close sendmail process
            $status = pclose($sendmail);
            if ($status !== 0) {
                $this->logger->error("Sendmail exited with status $status");
            }

            return $status === 0;
        } catch (Exception $e) {
            $this->logger->error('Sendmail error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Send mail via SMTP using Symfony Mailer
     */
    private function sendSmtp(
        string $to,
        string $subject,
        string $body,
        string $plainBody,
        array $headers,
        string $boundary
    ): bool {
        try {
            $transport = Transport::fromDsn($this->buildSmtpDsn());
            $mailer = new Mailer($transport);

            $fromEmail = $this->config->get('mail', 'from', 'poweradmin@example.com');
            $fromName = $this->config->get('mail', 'from_name', '');

            $email = (new Email())
                ->to($to)
                ->subject($subject)
                ->html($body);

            // Set from address with optional name
            if (!empty($fromName)) {
                $email->from(new \Symfony\Component\Mime\Address($fromEmail, $fromName));
            } else {
                $email->from($fromEmail);
            }

            // Add plain text version if provided
            if (!empty($plainBody)) {
                $email->text($plainBody);
            }

            $this->applySmtpHeaders($email, $headers);

            $mailer->send($email);
            return true;
        } catch (Exception $e) {
            $this->logger->error('Symfony Mailer SMTP error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Send mail via Logger (for development/debugging)
     *
     * This transport logs the email content instead of actually sending it.
     * Useful for development and debugging password reset tokens.
     */
    private function sendLogger(
        string $to,
        string $subject,
        string $body,
        string $plainBody,
        array $headers,
        string $boundary
    ): bool {
        $fromEmail = $this->config->get('mail', 'from', 'poweradmin@example.com');
        $fromName = $this->config->get('mail', 'from_name', '');

        // Set up email headers
        $mailHeaders = $this->getBaseHeaders($fromEmail, $fromName, $boundary);
        $mailHeaders = array_merge($mailHeaders, $headers);

        // Create a complete email representation for logging
        $emailMessage = "===== EMAIL DEBUG LOG =====\n";
        $emailMessage .= "To: $to\n";
        $emailMessage .= "From: " . (empty($fromName) ? $fromEmail : "$fromName <$fromEmail>") . "\n";
        $emailMessage .= "Subject: $subject\n";

        // Add all headers
        foreach ($mailHeaders as $name => $value) {
            $emailMessage .= "$name: $value\n";
        }

        $emailMessage .= "\n--- EMAIL BODY ---\n";

        // Include both HTML and plain text if available
        if (!empty($plainBody)) {
            $emailMessage .= "--- PLAIN TEXT VERSION ---\n";
            $emailMessage .= $plainBody . "\n\n";
            $emailMessage .= "--- HTML VERSION ---\n";
        }

        $emailMessage .= $body . "\n";
        $emailMessage .= "===== END EMAIL LOG =====\n";

        // The transport's output channel is error_log, so the message shows up (in Docker
        // too) whatever logging.type says; the application logger gets a copy.
        error_log($emailMessage);
        $this->logger->info('[POWERADMIN MAILER] Email sent via logger transport', [
            'to' => $to,
            'subject' => $subject,
            'from' => $fromEmail,
        ]);

        // Always return true since this is just logging
        return true;
    }

    /**
     * Verify that we can connect to the mail server
     * This tests basic connectivity before attempting to send mail
     *
     * @param string $host The mail server host (with protocol prefix if needed)
     * @param int $port The mail server port
     * @return bool True if connection was successful, false otherwise
     */
    public function canConnectToMailServer(string $host, int $port): bool
    {
        // Disable error output temporarily to prevent warnings
        $oldErrorReporting = error_reporting(0);

        // Try to establish a connection
        $socket = @fsockopen(IpHelper::socketHost($host), $port, $errno, $errstr, 5); // 5 second timeout is enough for testing

        // Restore error reporting
        error_reporting($oldErrorReporting);

        if (!$socket) {
            $this->logger->error("Mail server connection test failed: $errstr ($errno)");
            return false;
        }

        // If we got here, connection was successful
        fclose($socket);
        return true;
    }

    /**
     * Verify mail configuration is valid before attempting to send
     *
     * @return bool True if mail configuration is valid, false otherwise
     */
    public function isMailConfigurationValid(): bool
    {
        // Check if mail functionality is enabled
        if (!$this->config->get('mail', 'enabled', false)) {
            $this->logger->warning('Mail configuration check failed: mail functionality is disabled in configuration');
            return false;
        }

        $transportType = $this->transport();

        // For SMTP transport, verify connection to mail server
        if ($transportType === 'smtp') {
            $host = $this->config->get('mail', 'host', 'localhost');
            $port = $this->config->get('mail', 'port', 25);
            $encryption = $this->config->get('mail', 'encryption', '');

            // Set prefix for SSL connections (SMTPS on port 465)
            // For TLS (STARTTLS), we connect without encryption first, then upgrade
            $prefix = '';
            if ($encryption === 'ssl') {
                $prefix = 'ssl://';
            }

            return $this->canConnectToMailServer($prefix . $host, $port);
        }

        // For sendmail, check if the binary exists
        if ($transportType === 'sendmail') {
            $sendmailPath = $this->config->get('mail', 'sendmail_path', '/usr/sbin/sendmail -t -i');
            $sendmailBin = explode(' ', $sendmailPath)[0];

            if (!file_exists($sendmailBin) || !is_executable($sendmailBin)) {
                $this->logger->error("Sendmail binary not found or not executable: $sendmailBin");
                return false;
            }

            return true;
        }

        // Logger transport is always available (just logs emails)
        if ($transportType === 'logger') {
            return true;
        }

        // PHP mail() is always available
        return true;
    }

    /**
     * Build SMTP DSN for Symfony Mailer
     */
    /**
     * Custom headers on a Symfony message, skipping the ones the transport sets itself.
     *
     * @param array<string, string> $headers
     */
    private function applySmtpHeaders(Email $email, array $headers): void
    {
        foreach ($headers as $name => $value) {
            if (in_array(strtolower($name), ['x-mailer', 'mime-version', 'content-type'], true)) {
                continue;
            }
            // Address headers are typed in Symfony Mailer and refuse the text form
            if (strtolower($name) === 'reply-to') {
                $email->replyTo($value);
                continue;
            }
            $email->getHeaders()->addTextHeader($name, $value);
        }
    }

    private function buildSmtpDsn(): string
    {
        $host = $this->config->get('mail', 'host', 'localhost');
        $port = $this->config->get('mail', 'port', 25);
        $encryption = $this->config->get('mail', 'encryption', '');
        $username = $this->config->get('mail', 'username', '');
        $password = $this->config->get('mail', 'password', '');
        $auth = $this->config->get('mail', 'auth', false);

        // Build DSN based on encryption type
        $scheme = 'smtp';
        if ($encryption === 'ssl') {
            $scheme = 'smtps';
        }

        $dsn = $scheme . '://';

        // Add authentication if configured
        if ($auth && !empty($username)) {
            $dsn .= urlencode($username);
            if (!empty($password)) {
                $dsn .= ':' . urlencode($password);
            }
            $dsn .= '@';
        }

        $dsn .= IpHelper::socketHost($host) . ':' . $port;

        // Enforce STARTTLS when tls is configured. Symfony ignores a bare
        // ?encryption param, so use require_tls: the connection then fails instead
        // of silently falling back to a plaintext session (credentials, reset links).
        $options = [];
        if ($encryption === 'tls') {
            $options['require_tls'] = 'true';
        }

        if (!empty($options)) {
            $dsn .= '?' . http_build_query($options);
        }

        return $dsn;
    }

    /**
     * Get base headers for email
     */
    private function getBaseHeaders(string $fromEmail, string $fromName, string $boundary): array
    {
        $headers = [
            'From' => empty($fromName) ? $fromEmail : "$fromName <$fromEmail>",
            'X-Mailer' => 'Poweradmin Mailer',
            'MIME-Version' => '1.0',
        ];

        if (!empty($boundary)) {
            $headers['Content-Type'] = "multipart/alternative; boundary=\"$boundary\"";
        } else {
            $headers['Content-Type'] = 'text/html; charset=UTF-8';
        }

        return $headers;
    }

    /**
     * Construct message body (multipart if plain text is provided)
     */
    private function getMessageBody(string $htmlBody, string $plainBody, string $boundary): string
    {
        // If no plain text body is provided, just return the HTML body
        if (empty($plainBody)) {
            return $htmlBody;
        }

        // Otherwise, create a multipart message

        $message = "--$boundary\r\n";
        $message .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $message .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
        $message .= $plainBody . "\r\n\r\n";

        $message .= "--$boundary\r\n";
        $message .= "Content-Type: text/html; charset=UTF-8\r\n";
        $message .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
        $message .= $htmlBody . "\r\n\r\n";

        $message .= "--$boundary--";

        return $message;
    }
}
