<?php

namespace Admidio\Infrastructure;

use Admidio\Hooks\Hooks;
use Admidio\Infrastructure\Utils\FileSystemUtils;
use Admidio\Infrastructure\Utils\PhpIniUtils;
use Admidio\Infrastructure\Utils\StringUtils;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

/**
 * @brief Create and send a text or HTML email with attachments
 *
 * This class can be used to create an email object
 * and then send it.
 *
 * The object is created by calling the constructor:
 * Email()
 *
 * Now the sender is set:
 * setSender($address, $name = ‘’)
 * Parameters: $address - The email address
 *             $name    - The name of the sender (optional)
 *
 * Now you can add any number of recipients (To, Cc, Bcc) to the email in any order:
 * (optional and can be called multiple times, but at least one recipient must be set using one of the three functions)
 *
 * addRecipient($address, $name = ‘’)
 * addBlindCopy($address, $name = ‘’)
 *
 * Parameters: $address - The email address
 *             $name    - The sender's name (optional)
 *
 * Now set a subject (optional):
 * setSubject($subject)
 * Parameters: $subject - The text of the subject line
 *
 * Give the email a text:
 * setText($text)
 * Parameters: $text - The text of the email
 *
 * If necessary, you can have a copy of the email sent to yourself (optional):
 * setCopyToSenderFlag()
 *
 * If you want all recipients to be listed in the copy,
 * the following function must also be called (optional):
 * function setListRecipientsFlag()
 *
 * Method returns the maximum size of attachments
 * sizeUnit : ‘Byte’ = byte; ‘KiB’ = kibibyte; ‘MiB’ = mebibyte; ‘GiB’ = gibibyte; ‘TiB’ = tebibyte
 * getMaxAttachmentSize($sizeUnit = ‘MiB’)
 *
 * If the message is to be interpreted and sent as HTML code,
 * the following function must also be called (optional):
 * function sendDataAsHtml()
 *
 * Finally, the email must of course be sent:
 * function sendEmail();
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class Email extends PHPMailer
{
    public const SIZE_UNIT_BYTE = 'Byte';
    public const SIZE_UNIT_KIBIBYTE = 'KiB';
    public const SIZE_UNIT_MEBIBYTE = 'MiB';
    public const SIZE_UNIT_GIBIBYTE = 'GiB';
    public const SIZE_UNIT_TEBIBYTE = 'TiB';

    public const EMAIL_ALL_MEMBERS = 0;
    public const EMAIL_ONLY_ACTIVE_MEMBERS = 1;
    public const EMAIL_ONLY_FORMER_MEMBERS = 2;

    public const SENDINGMODE_BULK = 0;
    public const SENDINGMODE_SINGLE = 1;

    /**
     * @var string Plain text of email
     */
    private string $emText = '';
    /**
     * @var string HTML text of email
     */
    private string $emHtmlText = '';
    /**
     * @var array<int,string> Array with all recipients names
     */
    private array $emRecipientsNames = array();
    /**
     * @var array<string,string> E-Mail sender address and Name
     */
    private array $emSender = array();
    /**
     * @var bool
     */
    private bool $emListRecipients = false;
    /**
     * @var bool
     */
    private bool $emSendAsHTML = false;
    /**
     * @var int The sending mode from the settings: 0 = BULK, 1 = SINGLE
     */
    private int $sendingMode;
    /**
     * @var array<int,array<string,string>>
     */
    private array $emRecipientsArray = array();
    /**
     * @var array<int,array{email:string,success:bool,error:string}> Outcome per processed recipient address.
     */
    private array $emDeliveryOutcomes = array();
    /**
     * @var bool Whether the visible BCC To recipient was explicitly configured.
     */
    private bool $emBccVisibleRecipientConfigured = false;
    /**
     * @var array{email:string,name:string}
     */
    private array $emBccVisibleRecipient = array('email' => '', 'name' => '');
    /**
     * @var bool Whether deliver() replaces #recipient_*# placeholders per recipient address.
     */
    private bool $emReplaceRecipientPlaceholders = true;

    /**
     * Email constructor.
     * @throws \Admidio\Infrastructure\Exception
     * @throws Exception
     */
    public function __construct()
    {
        global $gL10n, $gSettingsManager, $gDebug;

        parent::__construct(true); // enable exceptions in PHPMailer

        $this->Timeout = 30; // set timeout to 30 seconds

        // set sending method
        if ($gSettingsManager->getString('mail_send_method') === 'SMTP') {
            $this->isSMTP();

            $this->Host = $gSettingsManager->getString('mail_smtp_host');
            $this->SMTPAuth = $gSettingsManager->getBool('mail_smtp_auth');
            $this->Port = $gSettingsManager->getInt('mail_smtp_port');
            $this->SMTPSecure = $gSettingsManager->getString('mail_smtp_secure');
            // only set auth type if there is a value, otherwise phpmailer will check all methods automatically
            if (strlen($gSettingsManager->getString('mail_smtp_authentication_type')) > 0) {
                $this->AuthType = $gSettingsManager->getString('mail_smtp_authentication_type');
            }
            $this->Username = $gSettingsManager->getString('mail_smtp_user');
            $this->Password = $gSettingsManager->getString('mail_smtp_password');

            if ($gDebug) {
                $this->setDebugMode();
            }
        } else {
            $this->isMail();
        }

        $this->sendingMode = $gSettingsManager->getInt('mail_sending_mode');
        // set language for error reporting
        $this->setLanguage($gL10n->getLanguageIsoCode());
        $this->CharSet = PHPMailer::CHARSET_UTF8;
        $this->setSender();
    }

    /**
     * Adds the name and address to the recipients list. The valid email address will only be added if it's not already
     * in the recipients list. The decision if the recipient will be sent as TO or BCC will be done later
     * in the email send process.
     * @param string $address A valid email address to which the email should be sent.
     * @param string $firstName The first name of the recipient that will be shown in the email header.
     * @param string $lastName The last name of the recipient that will be shown in the email header.
     * @param array $additionalFields Additional fields to map in a Key Value like Array. Not used at all yet.
     * @return bool Returns **true** if the address was added to the recipients list.
     */
    public function addRecipient(string $address, string $firstName = '', string $lastName = '', array $additionalFields = array()): bool
    {
        // Recipients must be Ascii-US formatted, so encode in MimeHeader
        $asciiName = stripslashes($firstName . ' ' . $lastName);

        // check if valid email address and if email not in the recipients array
        if (StringUtils::strValidCharacters($address, 'email')
            && !in_array($address, array_column($this->emRecipientsArray,  'email'))) {
            $recipient = array('name' => $asciiName,  'email' => $address, 'firstname' => $firstName, 'surname' => $lastName);
            $recipient = array_merge($recipient, $additionalFields);
            $this->emRecipientsArray[] = $recipient;
            $this->emRecipientsNames[] = $firstName . ' ' . $lastName;

            return true;
        }
        return false;
    }

    /**
     * Add the name and email address of all users of the role to the email as a normal recipient. If the system setting
     **mail_send_to_all_addresses** is set than all email addresses of the given users will be added.
     * @param string $roleUuid UUID of a role whose users should be the recipients of the email.
     * @param int $memberStatus Status of the members who should get the email. Possible values are
     *                          EMAIL_ALL_MEMBERS, EMAIL_ONLY_ACTIVE_MEMBERS, EMAIL_ONLY_FORMER_MEMBERS
     *                          The default value will be EMAIL_ONLY_ACTIVE_MEMBERS.
     * @return int Returns the number of added email addresses.
     * @throws \Admidio\Infrastructure\Exception
     */
    public function addRecipientsByRole(string $roleUuid, int $memberStatus = self::EMAIL_ONLY_ACTIVE_MEMBERS): int
    {
        global $gSettingsManager, $gProfileFields, $gDb, $gCurrentOrgId, $gCurrentUserId, $gValidLogin;

        $sqlEmailField = '';
        $numberRecipientsAdded = 0;

        // set condition if email should only send to the email address of the user field
        // with the internal name 'EMAIL'
        if (!$gSettingsManager->getBool('mail_send_to_all_addresses')) {
            $sqlEmailField = ' AND field.usf_name_intern = \'EMAIL\' ';
        }

        $queryParams = array(
            $gProfileFields->getProperty('LAST_NAME', 'usf_id'),
            $gProfileFields->getProperty('FIRST_NAME', 'usf_id'),
            $roleUuid,
            $gCurrentOrgId
        );

        if ($memberStatus === self::EMAIL_ONLY_FORMER_MEMBERS && $gSettingsManager->getBool('mail_show_former')) {
            // only former members
            $sqlConditions = '
                AND mem_end < ? -- DATE_NOW
                AND NOT EXISTS (
                    SELECT 1
                         FROM ' . TBL_MEMBERS . ' AS act
                        WHERE act.mem_rol_id = mem.mem_rol_id
                          AND act.mem_usr_id = mem.mem_usr_id
                          AND \'' . DATE_NOW . '\' BETWEEN act.mem_begin AND act.mem_end
                    )';
        } elseif ($memberStatus === self::EMAIL_ALL_MEMBERS && $gSettingsManager->getBool('mail_show_former')) {
            // former members and active members
            $sqlConditions = ' AND mem_begin < ? -- DATE_NOW ';
        } else {
            // only active members
            $sqlConditions = ' AND mem_begin <= ? -- DATE_NOW
                                       AND mem_end    > ? -- DATE_NOW ';
            $queryParams[] = DATE_NOW;
        }
        $queryParams[] = DATE_NOW;

        $sql = 'SELECT first_name.usd_value AS firstname, last_name.usd_value AS lastname, email.usd_value AS email
                          FROM ' . TBL_MEMBERS . ' mem
                    INNER JOIN ' . TBL_ROLES . '
                            ON rol_id = mem_rol_id
                    INNER JOIN ' . TBL_CATEGORIES . '
                            ON cat_id = rol_cat_id
                    INNER JOIN ' . TBL_USERS . '
                            ON usr_id = mem_usr_id
                    INNER JOIN ' . TBL_USER_DATA . ' AS email
                            ON email.usd_usr_id = usr_id
                           AND LENGTH(email.usd_value) > 0
                    INNER JOIN ' . TBL_USER_FIELDS . ' AS field
                            ON field.usf_id = email.usd_usf_id
                           AND field.usf_type = \'EMAIL\'
                               ' . $sqlEmailField . '
                     LEFT JOIN ' . TBL_USER_DATA . ' AS last_name
                            ON last_name.usd_usr_id = usr_id
                           AND last_name.usd_usf_id = ? -- $gProfileFields->getProperty(\'LAST_NAME\', \'usf_id\')
                     LEFT JOIN ' . TBL_USER_DATA . ' AS first_name
                            ON first_name.usd_usr_id = usr_id
                           AND first_name.usd_usf_id = ? -- $gProfileFields->getProperty(\'FIRST_NAME\', \'usf_id\')
                         WHERE rol_uuid      = ? -- $roleUuid
                           AND (  cat_org_id = ? -- $gCurrentOrgId
                               OR cat_org_id IS NULL )
                           AND usr_valid = true
                               ' . $sqlConditions;

        // if current user is logged in the user id must be excluded because we don't want
        // to send the email to himself
        if ($gValidLogin) {
            $sql .= '
                        AND usr_id <> ? -- $gCurrentUserId';
            $queryParams[] = $gCurrentUserId;
        }
        $statement = $gDb->queryPrepared($sql, $queryParams);

        if ($statement->rowCount() > 0) {
            // all email addresses will be attached as BCC
            while ($row = $statement->fetch()) {
                if (StringUtils::strValidCharacters($row['email'], 'email')
                    && $this->addRecipient($row['email'], (string)$row['firstname'], (string)$row['lastname'])) {
                    ++$numberRecipientsAdded;
                }
            }
        }


        return $numberRecipientsAdded;
    }

    /**
     * Add the name and email address of the given user UUID to the email as a normal recipient. If the system setting
     **mail_send_to_all_addresses** is set than all email addresses of the given user will be added.
     * @param string $userUuid UUID of a user who should be the recipient of the email.
     * @return int Returns the number of added email addresses.
     * @throws \Admidio\Infrastructure\Exception
     */
    public function addRecipientsByUser(string $userUuid): int
    {
        global $gSettingsManager, $gProfileFields, $gDb;

        $sqlEmailField = '';
        $numberRecipientsAdded = 0;

        // set condition if email should only send to the email address of the user field
        // with the internal name 'EMAIL'
        if (!$gSettingsManager->getBool('mail_send_to_all_addresses')) {
            $sqlEmailField = ' AND field.usf_name_intern = \'EMAIL\' ';
        }

        $sql = 'SELECT first_name.usd_value AS firstname, last_name.usd_value AS lastname, email.usd_value AS email
                  FROM ' . TBL_USERS . '
            INNER JOIN ' . TBL_USER_DATA . ' AS email
                    ON email.usd_usr_id = usr_id
                   AND LENGTH(email.usd_value) > 0
            INNER JOIN ' . TBL_USER_FIELDS . ' AS field
                    ON field.usf_id = email.usd_usf_id
                   AND field.usf_type = \'EMAIL\'
                       ' . $sqlEmailField . '
            INNER JOIN ' . TBL_USER_DATA . ' AS last_name
                    ON last_name.usd_usr_id = email.usd_usr_id
                   AND last_name.usd_usf_id = ? -- $gProfileFields->getProperty(\'LAST_NAME\', \'usf_id\')
            INNER JOIN ' . TBL_USER_DATA . ' AS first_name
                    ON first_name.usd_usr_id = email.usd_usr_id
                   AND first_name.usd_usf_id = ? -- $gProfileFields->getProperty(\'FIRST_NAME\', \'usf_id\')
                 WHERE usr_uuid = ? -- $userUuid ';

        $statement = $gDb->queryPrepared($sql, array($gProfileFields->getProperty('LAST_NAME', 'usf_id'), $gProfileFields->getProperty('FIRST_NAME', 'usf_id'), $userUuid));

        if ($statement->rowCount() > 0) {
            // all email addresses will be attached as BCC
            while ($row = $statement->fetch()) {
                if (StringUtils::strValidCharacters($row['email'], 'email')
                    && $this->addRecipient($row['email'], $row['firstname'], $row['lastname'])) {
                    ++$numberRecipientsAdded;
                }
            }
        }

        return $numberRecipientsAdded;
    }

    /**
     * Return the delivery outcome of every processed recipient address.
     *
     * The list is available after sendEmail(), also when the transport threw an error for some
     * addresses or batches. It allows callers to distinguish a total failure from a partial
     * delivery without relying on the aggregated exception alone.
     *
     * @return array<int,array{email:string,success:bool,error:string}>
     */
    public function getDeliveryOutcomes(): array
    {
        return $this->emDeliveryOutcomes;
    }

    /**
     * Return whether at least one recipient address was delivered successfully.
     *
     * @return bool
     */
    public function hasSuccessfulDeliveries(): bool
    {
        foreach ($this->emDeliveryOutcomes as $outcome) {
            if ($outcome['success']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Return all recipient addresses that were delivered successfully.
     *
     * @return array<int,string>
     */
    public function getSuccessfulRecipientEmails(): array
    {
        $successful = array();
        foreach ($this->emDeliveryOutcomes as $outcome) {
            if ($outcome['success']) {
                $successful[] = $outcome['email'];
            }
        }

        return array_values(array_unique($successful));
    }

    /**
     * Return the recipients currently added to this mail.
     *
     * @return array<int,array<string,string>>
     */
    public function getRecipients(): array
    {
        return $this->emRecipientsArray;
    }

    /**
     * Explicitly configure the visible To address used for BCC deliveries.
     *
     * Once configured, Email::deliver() will never fall back to the logged-in user. An invalid or
     * empty address disables the visible To entry instead.
     *
     * @param string $email Visible To address.
     * @param string $name Display name for the visible To address.
     */
    public function setBccVisibleRecipient(string $email, string $name = ''): void
    {
        $this->emBccVisibleRecipientConfigured = true;
        $this->emBccVisibleRecipient = array('email' => $email, 'name' => $name);
    }

    /**
     * Enable or disable the generic recipient placeholder replacement in deliver().
     *
     * SystemMail renders user and recipient placeholders itself from the original template with
     * context-specific escaping. Disabling the second pass prevents placeholders contained in
     * rendered profile values from being expanded again.
     *
     * @param bool $enabled Whether deliver() should replace #recipient_*# placeholders.
     */
    public function setRecipientPlaceholderReplacementEnabled(bool $enabled): void
    {
        $this->emReplaceRecipientPlaceholders = $enabled;
    }

    /**
     * Record the delivery outcome of one recipient address.
     *
     * @param string $email Recipient address.
     * @param bool $success Whether delivery succeeded.
     * @param string $error Error message for a failed delivery.
     */
    private function recordDeliveryOutcome(string $email, bool $success, string $error = ''): void
    {
        $this->emDeliveryOutcomes[] = array(
            'email' => $email,
            'success' => $success,
            'error' => $error
        );
    }

    /**
     * Adds the name and address to the carbon copy recipients list. The valid email address will only be
     * added if it's not already in the recipients list.
     * @param string $address A valid email address to which the email should be sent.
     * @param string $firstName The first name of the recipient that will be shown in the email header.
     * @param string $lastName The last name of the recipient that will be shown in the email header.
     * @return void Returns **true** if the address was added to the recipients list otherwise the error message
     * @throws Exception
     */
    public function addCopy(string $address, string $firstName = '', string $lastName = ''): void
    {
        $this->addCC($address, $firstName . ' ' . $lastName);
        $this->emRecipientsNames[] = $lastName;
    }

    /**
     * Get the count of all recipients that are currently set for this email.
     * @return int Returns the number of recipients currently set for this email.
     */
    public function countRecipients(): int
    {
        return count($this->emRecipientsArray);
    }

    /**
     * Returns the maximum size of an attachment
     * @param string $sizeUnit 'Byte' = byte, 'KiB' = kibibyte, 'MiB' = mebibyte, 'GiB' = gibibyte, 'TiB' = tebibyte
     * @param int $precision The number of decimal digits to round to
     * @return float The maximum attachment size in the given size-unit
     * @throws \Admidio\Infrastructure\Exception
     */
    public static function getMaxAttachmentSize(string $sizeUnit = self::SIZE_UNIT_BYTE, int $precision = 1): float
    {
        global $gSettingsManager;

        $maxUploadSize = PhpIniUtils::getUploadMaxSize();
        $currentAttachmentSize = $gSettingsManager->getInt('max_email_attachment_size') * 1024 ** 2;

        $attachmentSize = min($maxUploadSize, $currentAttachmentSize);

        switch ($sizeUnit) {
            case self::SIZE_UNIT_TEBIBYTE: // fallthrough
                $attachmentSize /= 1024;
            // no break
            case self::SIZE_UNIT_GIBIBYTE: // fallthrough
                $attachmentSize /= 1024;
            // no break
            case self::SIZE_UNIT_MEBIBYTE: // fallthrough
                $attachmentSize /= 1024;
            // no break
            case self::SIZE_UNIT_KIBIBYTE: // fallthrough
                $attachmentSize /= 1024;
            // no break
            default:
        }

        return round($attachmentSize, $precision);
    }

    /**
     * Get the email address and name of the sender.
     * @return array Returns an array with the email address and name of the sender.
     */
    public function getSender(): array
    {
        return $this->emSender;
    }

    /**
     * Create the message body from the HTML text. Images that are given as data URI are embedded here with a
     * short Content-ID before PHPMailer handles the rest of the HTML. PHPMailer would use the domain of the
     * sender address in the Content-ID, and with PHP mail() it encodes every header that is longer than
     * 47 characters. With a sender domain of more than 14 characters the Content-ID then doesn't match the
     * cid reference in the HTML anymore and mail clients don't show the image (PHPMailer/PHPMailer#1864).
     * @param string $message HTML message string
     * @param string $basedir Absolute path to a base directory to prepend to relative paths to images
     * @param bool|callable $advanced Whether to use the internal HTML to text converter or your own custom converter
     * @return string The transformed message body
     * @throws Exception
     */
    public function msgHTML($message, $basedir = '', $advanced = false)
    {
        preg_match_all('/(?<!-)(src|background)=["\'](.*)["\']/Ui', $message, $images);

        foreach ($images[2] as $imageIndex => $url) {
            // the same data URIs that PHPMailer would embed
            if (!preg_match('#^data:(image/(?:jpe?g|gif|png));?(base64)?,(.+)#', $url, $match)) {
                continue;
            }

            if ($match[2] === static::ENCODING_BASE64) {
                $data = base64_decode($match[3]);
            } elseif ($match[2] === '') {
                $data = rawurldecode($match[3]);
            } else {
                continue;
            }

            // 16 characters of the hash and the fixed domain keep the Content-ID short enough
            $cid = substr(hash('sha256', $data), 0, 16) . '@admidio';

            if (!$this->cidExists($cid)) {
                $this->addStringEmbeddedImage($data, $cid, 'embed' . $imageIndex, static::ENCODING_BASE64, $match[1]);
            }
            $message = str_replace($images[0][$imageIndex], $images[1][$imageIndex] . '="cid:' . $cid . '"', $message);
        }

        return parent::msgHTML($message, $basedir, $advanced);
    }

    /**
     * Set a debug modus for sending emails. This will only be useful if you use smtp for sending
     * emails. If you still use PHP mail() there fill be no debug output. With the parameter
     **$outputGlobalVar** you have the option to put the output in a global variable
     **$GLOBALS['phpmailer_output_debug']**. Otherwise, the output will go to the Admidio log files.
     * @param bool $outputGlobalVar Put the output in a global variable **$GLOBALS['phpmailer_output_debug']**.
     */
    public function setDebugMode(bool $outputGlobalVar = false): void
    {
        global $gLogger;

        $this->SMTPDebug = SMTP::DEBUG_SERVER;

        if ($outputGlobalVar) {
            $this->Debugoutput = function ($str, $level) {
                if (isset($GLOBALS['phpmailer_output_debug'])) {
                    $GLOBALS['phpmailer_output_debug'] .= $level . ': ' . $str . '<br />';
                } else {
                    $GLOBALS['phpmailer_output_debug'] = $level . ': ' . $str . '<br />';
                }
            };
        } else {
            $this->Debugoutput = $gLogger;
        }
    }

    /**
     * The mail will be sent as HTML email
     */
    public function setHtmlMail(): void
    {
        $this->emSendAsHTML = true;
    }

    /**
     * Return whether the mail is sent as HTML.
     * @return bool
     */
    public function isHtmlMail(): bool
    {
        return $this->emSendAsHTML;
    }

    /**
     * Set a flag that all recipients will be separately listed in the copy of the mail to the sender.
     */
    public function setListRecipientsFlag(): void
    {
        $this->emListRecipients = true;
    }

    /**
     * Method adds sender name and email. But the system preferences for sending email will be considered.
     * If the system preference **mail_sender_mode** is set to 1 (default) or 2, then the email will be sent from
     * the email address and not from the email address of the sender. In the case pf value 1, the email address
     * of the sender will be added as a reply-to address so that a reply to the email will go to the sender and
     * not to the domain email address.
     * @param string $email The email address of the sender
     * @param string $name The name of the sender
     * @return void
     * @throws \Admidio\Infrastructure\Exception|Exception
     */
    public function setSender(string $email = '', string $name = ''): void
    {
        global $gSettingsManager, $gValidLogin;

        // if no email address is given and the user is logged in, then use the email address of the current user
        if ($email === '' && $gValidLogin) {
            global $gCurrentUser;

            $email = $gCurrentUser->getValue('EMAIL');
            $name = $gCurrentUser->getValue('FIRST_NAME') . ' ' . $gCurrentUser->getValue('LAST_NAME');
        }

        if ($gSettingsManager->getInt('mail_sender_mode') === 2) {
            // mail will be sent from the domain email address
            $senderName = $gSettingsManager->getString('mail_sender_name');
            $senderEmail = $gSettingsManager->getString('mail_sender_email');
        } elseif ($gSettingsManager->getInt('mail_sender_mode') === 1 || !$gValidLogin) {
            // mail will be sent from the domain email address, but if someone wants to reply to this mail then
            // this should go to the users email, so add a separate reply-to address
            if ($email !== '' && StringUtils::strValidCharacters($email, 'email')) {
                $this->addReplyTo($email, $name);
            }
            $senderName = $gSettingsManager->getString('mail_sender_name');
            $senderEmail = $gSettingsManager->getString('mail_sender_email');
        } else {
            // mail will be sent from the email address set in this function
            $senderName = $name;
            $senderEmail = $email;
        }

        $this->emSender = array('email' => $senderEmail, 'name' => $senderName);

        $this->setFrom($senderEmail, $senderName);
    }

    /**
     * Set the subject of the email
     * @param string $subject A text that should be the subject of the email
     * @return bool Returns **false** if the parameter has no text
     */
    public function setSubject(string $subject): bool
    {
        if ($subject !== '') {
            $this->Subject = stripslashes($subject);
            return true;
        }
        return false;
    }

    /**
     * Add the template text to the email message and replace the placeholders of the template.
     * @param string $text Email text that should be sent
     * @param string $senderName Firstname and lastname of email sender
     * @param string $senderEmail The email address of the sender
     * @param string $senderUuid The unique ID of the sender.
     * @param string $recipients List with firstname and lastname of all recipients of this mail
     * @throws \Admidio\Infrastructure\Exception
     */
    public function setTemplateText(string $text, string $senderName, string $senderEmail, string $senderUuid, string $recipients): void
    {
        global $gValidLogin, $gCurrentOrganization, $gSettingsManager, $gL10n;


        // load the template and set the new email body with template
        try {
            $emailTemplateText = FileSystemUtils::readFile(ADMIDIO_PATH . FOLDER_DATA . '/mail_templates/' . $gSettingsManager->getString('mail_template'));
        } catch (\RuntimeException) {
            $emailTemplateText = '#message#';
        }

        if (!$gValidLogin) {
            $senderName .= ' (' . $gL10n->get('SYS_SENDER_NOT_LOGGED_IN') . ') ';
        }

        // replace all line feeds within the mailtext into simple breaks because only those are valid within mails
        $text = str_replace("\r\n", "\n", $text);

        // replace parameters in email template
        $replaces = array(
            '#sender#' => $senderName,
            '#sender_name#' => $senderName,
            '#sender_email#' => $senderEmail,
            '#sender_uuid#' => $senderUuid,
            '#message#' => $text,
            '#receiver#' => $recipients,
            '#recipients#' => $recipients,
            '#organization_name#' => $gCurrentOrganization->getValue('org_longname'),
            '#organization_shortname#' => $gCurrentOrganization->getValue('org_shortname'),
            '#organization_website#' => $gCurrentOrganization->getValue('org_homepage')
        );
        $emailHtmlText = StringUtils::strMultiReplace($emailTemplateText, $replaces);

        // now remove HTML und CSS from template
        $emailText = strip_tags($emailHtmlText, '<style>');
        if (strpos($emailText, '</style>') > 0) {
            $substring = substr($emailText, strpos($emailText, '<style'), strpos($emailText, '</style>') + 6);
            $emailText = str_replace($substring, '', $emailText);
        }
        // remove line feeds from html \r\n but don't remove the linefeed from the message \n
        $emailText = str_replace(array("\t", "\r\n"), '', $emailText);
        $emailText = trim($emailText);

        $this->emText = $emailText;
        $this->emHtmlText = $emailHtmlText;
    }


    /**
     * Add the user specific template text to the email message and replace the placeholders of the template.
     *
     * The values are escaped before they are inserted into an HTML mail. The replacement is done
     * in one pass so an inserted value cannot expand another recipient placeholder.
     *
     * @param string $text Email text that should be sent.
     * @param string $firstName Recipient's first name.
     * @param string $surname Recipient's surname.
     * @param string $email Recipient's email address.
     * @param string $name Recipient's first name and surname.
     * @param bool $html Whether the text is inserted into an HTML mail.
     * @return string Text with recipient placeholders replaced.
     */
    private function setUserSpecificTemplateText(string $text, string $firstName, string $surname, string $email, string $name, bool $html = false): string
    {
        // replace all line feeds within the mailtext into simple breaks because only those are valid within mails
        $text = str_replace("\r\n", "\n", $text);

        if ($html) {
            $firstName = htmlspecialchars($firstName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $surname = htmlspecialchars($surname, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $email = htmlspecialchars($email, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $name = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        // replace parameters in email template in one pass
        $replaces = array(
            '#recipient_firstname#' => $firstName,
            '#recipient_lastname#' => $surname,
            '#recipient_email#' => $email,
            '#recipient_name#' => $name
        );
        return strtr($text, $replaces);
    }

    /**
     * Method to pass the message text to the email.
     * @param string $text
     */
    public function setText(string $text): void
    {
        // replace all line feeds within the mailtext into simple breaks because only those are valid within mails
        $text = str_replace("\r\n", "\n", $text);

        $this->emText .= strip_tags($text);
        $this->emHtmlText .= $text;
    }

    /**
     * Sends a copy of the mail back to the current user. The subject of the copy mail will be extended by the text
     * "Carbon Copy". If the flag emListRecipients is set than all recipients of the mail will be listed in the copy
     * mail. Also, a separate header with info of the copy mail will be added to the mail text. The text of this
     * header depends on if the mail will be sent as HTML or as plain text.
     * @return bool Returns **true** if the copy mail was sent successfully.
     * @throws \Admidio\Infrastructure\Exception|Exception
     */
    public function sendCopyEmail(): bool
    {
        global $gL10n, $gCurrentUser, $gValidLogin;

        if ($gValidLogin) {
            // remove all recipients
            $this->clearAllRecipients();

            $this->Subject = $gL10n->get('SYS_CARBON_COPY') . ': ' . $this->Subject;

            // add a separate header with info of the copy mail
            if ($this->emSendAsHTML) {
                $copyHeader = $gL10n->get('SYS_COPY_OF_YOUR_EMAIL') . ':' . static::$LE . '<hr style="border: 1px solid;" />' .
                    static::$LE . static::$LE;
            } else {
                $copyHeader = $gL10n->get('SYS_COPY_OF_YOUR_EMAIL') . ':' . static::$LE .
                    '*****************************************************************************************************************************' .
                    static::$LE . static::$LE;
            }

            // if the flag emListRecipients is set than list all recipients of the mail
            if ($this->emListRecipients) {
                $copyHeader = $gL10n->get('SYS_MESSAGE_WENT_TO') . ':' . static::$LE . static::$LE .
                    implode(static::$LE, $this->emRecipientsNames) . static::$LE . static::$LE . $copyHeader;
            }

            $this->emText = $copyHeader . $this->emText;
            $this->emHtmlText = nl2br($copyHeader) . $this->emHtmlText;

            // add the text of the message
            if ($this->emSendAsHTML) {
                $this->msgHTML($this->emHtmlText);
            } else {
                $this->Body = $this->emText;
            }

            // now set the current user as the recipients of the copy mail
            $this->addAddress($gCurrentUser->getValue('EMAIL'), $gCurrentUser->getValue('FIRST_NAME') . ' ' . $gCurrentUser->getValue('LAST_NAME'));

            return $this->send();
        } else {
            return false;
        }
    }

    /**
     * Method will send the email to all recipients. Therefore, the method will evaluate how to send the email.
     * If it's necessary all recipients will be added to BCC and also smaller packages of recipients will be
     * created. So maybe several emails will be sent. Also, a copy to the sender will be sent if the preferences are set.
     * If the Sending Mode is set to "SINGLE" every e-mail will be sent on its own, so there will be sent out a lot of emails.
     * @return bool Returns **true** if the email was sent successfully to all recipients.
     *              If at least one email could not be sent, the method will return **false** and an exception
     *              will be thrown with more details about the error.
     * @throws Exception|\Admidio\Infrastructure\Exception
     */
    public function sendEmail(): bool
    {
        global $gDisableEmailSending;

        $this->emDeliveryOutcomes = array();

        // If email sending is disabled in the config.php than don't send emails.
        // This should only be used for demo systems so the email UI should still be there.
        if (isset($gDisableEmailSending) && $gDisableEmailSending) {
            foreach ($this->emRecipientsArray as $recipient) {
                $this->recordDeliveryOutcome((string) $recipient['email'], true);
            }
            return true;
        }

        // The recipients are decided here, once, before anything is sent, so that a callback which
        // removes an address removes it from every package the delivery splits the mail into. It has
        // to answer with an array of the same shape: one entry per recipient with the keys email,
        // name, firstname and surname.
        $this->emRecipientsArray = Hooks::applyTypedFilters('email_recipients', $this->emRecipientsArray, $this->Subject);
        $recipientCount = count($this->emRecipientsArray);

        // In single mode or with several packages of recipients more than one mail is sent. Keep the
        // SMTP connection open until all of them are delivered, so only the first mail needs the
        // connection setup, the TLS handshake and the login.
        $this->SMTPKeepAlive = true;

        try {
            $this->deliver();
        } catch (\Throwable $exception) {
            Hooks::doActionCatchErrors('email_failed', $this->Subject, $recipientCount, $exception->getMessage());

            throw $exception;
        } finally {
            $this->smtpClose();
            $this->SMTPKeepAlive = false;
        }

        Hooks::doActionCatchErrors('email_sent', $this->Subject, $recipientCount);

        return true;
    }

    /**
     * Send the current message over the SMTP connection that is kept open for all mails of one sending.
     * Some servers accept only a limited number of mails per connection and close it, e.g. with
     * "421 too many messages". If the connection is closed after a failed mail, the mail is sent once more
     * over a new connection. If the connection is still open, e.g. because a recipient was rejected, the
     * mail is not sent again, because it could already have been delivered to the other recipients.
     * @return bool Returns **true** if the mail was sent.
     * @throws Exception
     */
    private function sendKeepingConnection(): bool
    {
        try {
            return $this->send();
        } catch (Exception $e) {
            if (!$this->SMTPKeepAlive || $this->Mailer !== 'smtp' || $this->getSMTPInstance()->connected()) {
                throw $e;
            }

            $this->smtpClose();
            return $this->send();
        }
    }

    /**
     * Hand the message to PHPMailer, in as many packages as the configured number of recipients per
     * mail requires.
     *
     * The two diagnostics of sendEmail() are given the subject, the number of recipients and, for a
     * failure, the error - never this object. PHPMailer keeps the SMTP user name and password in
     * public properties, so a callback that was handed the message would be handed the credentials of
     * the installation with it.
     *
     * @return void
     * @throws \Admidio\Infrastructure\Exception|Exception
     */
    private function deliver(): void
    {
        global $gSettingsManager, $gCurrentOrganization, $gLogger, $gDebug, $gValidLogin, $gCurrentUser, $gL10n;

        $errorMessage = '';
        $errorRecipients = array();

        // If sending mode is "SINGLE" every E-mail is sent on its own, so we do not need to check anything else here
        if ($this->sendingMode == Email::SENDINGMODE_SINGLE) {
            foreach ($this->emRecipientsArray as $recipient) {
                try {
                    $this->clearAllRecipients();
                    $this->addAddress($recipient[ 'email'], $recipient['name']);
                    if ($gDebug) {
                        $gLogger->notice('Email send as TO to ' . $recipient['name'] . ' (' . $recipient[ 'email'] . ')');
                    }

                    // add body to the email
                    if ($gValidLogin && $this->emReplaceRecipientPlaceholders) {
                        if ($this->emSendAsHTML) {
                            $html = $this->setUserSpecificTemplateText($this->emHtmlText, $recipient['firstname'], $recipient['surname'], $recipient[ 'email'], $recipient['name'], true);
                            $this->msgHTML($html);
                        } else {
                            $txt = $this->setUserSpecificTemplateText($this->emText, $recipient['firstname'], $recipient['surname'], $recipient[ 'email'], $recipient['name']);
                            $this->Body = $txt;
                        }
                    } else {
                        if ($this->emSendAsHTML) {
                            $this->msgHTML($this->emHtmlText);
                        } else {
                            $this->Body = $this->emText;
                        }
                    }

                    // now send mail
                    $this->sendKeepingConnection();
                    $this->recordDeliveryOutcome((string) $recipient['email'], true);
                } catch (Exception $e) {
                    $this->recordDeliveryOutcome((string) $recipient['email'], false, $e->getMessage());
                    $errorMessage = $e->getMessage();
                    $errorRecipients[] = $recipient['name'] . ' (' . $recipient[ 'email'] . ')';
                }
            }

            if ($errorMessage !== '') {
                if ($gCurrentUser->isAdministrator()) {
                    throw new \Admidio\Infrastructure\Exception('SYS_EMAIL_NOT_SEND_TO_RECIPIENTS', array($errorMessage, implode('<br />', $errorRecipients)));
                } else {
                    throw new \Admidio\Infrastructure\Exception('SYS_EMAIL_NOT_SEND_TO_RECIPIENTS', array($errorMessage, count($errorRecipients) . ' ' . $gL10n->get('SYS_RECIPIENT')));
                }
            }
        } else {
            // add body to the email
            if ($this->emSendAsHTML) {
                $this->msgHTML($this->emHtmlText);
            } else {
                $this->Body = $this->emText;
            }

            // if there is a limit of email recipients than split the recipients into smaller packages
            $batchSize = max(1, (int) $gSettingsManager->getInt('mail_number_recipients'));
            $recipientsArrays = array_chunk($this->emRecipientsArray, $batchSize);

            foreach ($recipientsArrays as $recipientsArray) {
                try {
                    // if number of bcc recipients = 1 then send the mail directly to the user and not as bcc
                    if ($this->countRecipients() === 1) {
                        // remove all current recipients from mail
                        $this->clearAllRecipients();

                        $this->addAddress($recipientsArray[0][ 'email'], $recipientsArray[0]['name']);
                        if ($gDebug) {
                            $gLogger->notice('Email send as TO to ' . $recipientsArray[0]['name'] . ' (' . $recipientsArray[0][ 'email'] . ')');
                        }
                    } elseif ($gSettingsManager->getBool('mail_into_to')) {
                        // remove all current recipients from mail
                        $this->clearAllRecipients();

                        // add all recipients as bcc to the mail
                        foreach ($recipientsArray as $recipientTO) {
                            $this->addAddress($recipientTO[ 'email'], $recipientTO['name']);
                            if ($gDebug) {
                                $gLogger->notice('Email send as TO to ' . $recipientTO['name'] . ' (' . $recipientTO[ 'email'] . ')');
                            }
                        }
                    } else {
                        if ($this->emBccVisibleRecipientConfigured) {
                            // Replace every previous recipient so an explicitly configured visible
                            // address never mixes with a sender address chosen for another batch.
                            $this->clearAllRecipients();
                        } else {
                            // remove only all BCC because to-address could be explicit set if undisclosed recipients won't work
                            $this->clearBCCs();
                        }

                        // normally we need no To-address and set "undisclosed recipients", but if
                        // that won't work than the following address will be set
                        $visibleRecipientSetting = (int)$gSettingsManager->get('mail_recipients_with_roles');
                        if ($this->emBccVisibleRecipientConfigured && $visibleRecipientSetting > 0) {
                            $visibleRecipient = $this->emBccVisibleRecipient;
                            if (StringUtils::strValidCharacters((string) ($visibleRecipient['email'] ?? ''), 'email')) {
                                $this->addAddress($visibleRecipient['email'], (string) ($visibleRecipient['name'] ?? ''));
                            }
                        } elseif ($gValidLogin && $visibleRecipientSetting === 1) {
                            // fill recipient with sender address to prevent problems with provider
                            $this->addAddress($gCurrentUser->getValue('EMAIL'), $gCurrentUser->getValue('FIRST_NAME') . ' ' . $gCurrentUser->getValue('LAST_NAME'));
                        } elseif ($visibleRecipientSetting === 2
                            || (!$gValidLogin && $visibleRecipientSetting === 1)) {
                            // fill recipient with administrators address to prevent problems with provider
                            $this->addAddress($gCurrentOrganization->getValue('org_email_administrator'), $gL10n->get('SYS_ADMINISTRATOR'));
                        }

                        // add all recipients as bcc to the mail
                        foreach ($recipientsArray as $recipientBCC) {
                            $this->addBCC($recipientBCC[ 'email'], $recipientBCC['name']);
                            if ($gDebug) {
                                $gLogger->notice('Email send as BCC to ' . $recipientBCC['name'] . ' (' . $recipientBCC[ 'email'] . ')');
                            }
                        }
                    }

                    // now send mail
                    $this->sendKeepingConnection();
                    foreach ($recipientsArray as $recipient) {
                        $this->recordDeliveryOutcome((string) $recipient['email'], true);
                    }
                } catch (Exception $e) {
                    foreach ($recipientsArray as $recipient) {
                        $this->recordDeliveryOutcome((string) $recipient['email'], false, $e->getMessage());
                    }
                    throw $e;
                }
            }
        }

        // initialize recipient addresses so same email could be sent to other recipients
        $this->emRecipientsNames = array();
        $this->clearAddresses();
    }

    /**
     * Send a notification email to all members of the notification role. This role is configured within the
     * global preference **system_notifications_role**.
     * @param string $subject The subject of the email.
     * @param string $message The body of the email.
     * @return bool Returns **true** if the notification was sent
     * @throws \Admidio\Infrastructure\Exception|Exception
     */
    public function sendNotification(string $subject, string $message): bool
    {
        global $gSettingsManager, $gCurrentOrganization, $gCurrentUser;

        if ($gSettingsManager->getBool('system_notifications_enabled')) {
            // Send notification to configured role
            $this->addRecipientsByRole($gSettingsManager->getString('system_notifications_role'));
            $this->setSubject($gCurrentOrganization->getValue('org_shortname') . ': ' . $subject);

            // send HTML if preference is set
            if ($gSettingsManager->getBool('mail_html_registered_users')) {
                $this->setHtmlMail();
            } else {
                // HTML linebreaks should be converted in simple linefeed
                $message = str_replace('<br />', "\n", $message);
            }

            $this->setText($message);
            $returnCode = $this->sendEmail();

            // if something went wrong then throw an exception with the error message
            if ($returnCode !== true) {
                throw new \Admidio\Infrastructure\Exception('SYS_EMAIL_NOT_SEND', array($gCurrentOrganization->getValue('org_email_administrator'), $returnCode));
            }

            return true;
        }
        return false;
    }
}

