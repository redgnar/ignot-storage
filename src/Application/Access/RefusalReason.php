<?php

declare(strict_types=1);

namespace App\Application\Access;

/** Why access was refused, for whoever runs the store: the caller is never told. */
enum RefusalReason: string
{
    case NoToken = 'no token, or a malformed one';
    case TokenInTwoPlaces = 'a token in the header and in the address';
    case TokenInAddress = 'a token in the address that is not for one file';
    case TokenUnknown = 'an unknown or withdrawn token';
    case TokenEnded = 'an ended token';
    case ValueMissing = 'the token has no value for a parameter';
    case ValueUnfit = 'a value of the token does not fit its field';
    case TokenForOneFile = 'the token is for one file';
    case TypeNotReadable = 'the profile shows nothing of the type, or does not fit it';
    case ChangesNotReadable = 'changes are asked for with a filter in the profile';
    case WriteNotAllowed = 'the profile does not allow the write';
    case UnknownApplication = 'no known application key';
}
