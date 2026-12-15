<?php

namespace App\Application\WhatsApp;

enum WhatsAppDeliveryState: string
{
    case Pending = 'pending';
    case Sending = 'sending';
    case Accepted = 'accepted';
    case Delivered = 'delivered';
    case Failed = 'failed';
    case Uncertain = 'uncertain';
}
