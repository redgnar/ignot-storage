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
    case TokenTooLarge = 'a token that is too large';
    case SignedTokenUnreadable = 'a signed token that cannot be read, or does not say by whom and with which key';
    case IssuerUnknown = 'a signed token of an issuer that is not registered';
    case KeyUnknown = 'a signed token that names a key its issuer does not have';
    case SignatureWrong = 'a signed token that was not signed with the key and the algorithm of its issuer';
    case AnotherAudience = 'a signed token that is not for this store';
    case TimeMissing = 'a signed token that does not say when it was issued and when it ends';
    case LifeTooLong = 'a signed token that is valid for longer than its issuer may say';
    case NotYetValid = 'a signed token from the future';
    case IssuedTooEarly = 'a signed token issued before the moment its registration names';
    case ProfileNotGiven = 'a signed token that names no profile its issuer may give';
    case ProfileGone = 'a signed token for a profile that is not there any more';
    case ClaimOfAnotherKind = 'a signed token with a claim that is not one value';
    case ActorUnfit = 'a signed token that does not say who reads, or not as it can be kept';
    case ValueMissing = 'the token has no value for a parameter';
    case ValueUnfit = 'a value of the token does not fit its field';
    case TokenForOneFile = 'the token is for one file';
    case TypeNotReadable = 'the profile shows nothing of the type, or does not fit it';
    case ChangesNotReadable = 'changes are asked for with a filter in the profile';
    case UnknownApplication = 'no known application key';
}
