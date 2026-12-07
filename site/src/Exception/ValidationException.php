<?php

namespace Joomla\Component\Regforms\Site\Exception;

defined('_JEXEC') or die;

/**
 * A rejection whose message is safe to show to the public user.
 * Any other exception reaching a controller is logged and replaced by a generic message.
 */
class ValidationException extends \RuntimeException
{
}
