<?php

namespace Joomla\Component\Regforms\Site\Exception;

defined('_JEXEC') or die;

/**
 * The bounce mailbox could not be read (ImapClient): the message is for the admin and never contains the password.
 */
class ImapException extends \RuntimeException
{
}
