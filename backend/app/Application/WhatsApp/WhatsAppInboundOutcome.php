<?php

namespace App\Application\WhatsApp;

enum WhatsAppInboundOutcome
{
    case Accepted;
    case Duplicate;
    case ConflictingMessage;
}
