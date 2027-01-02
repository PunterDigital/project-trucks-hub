<?php

namespace App\Enums;

/** The answers to "How did you hear about us?" after sign-up (#8704). */
enum HeardFrom: string
{
    case Friend = 'friend';
    case Reddit = 'reddit';
    case Discord = 'discord';
    case Steam = 'steam';
    case TruckersMp = 'truckersmp';
    case YouTube = 'youtube';
    case Instagram = 'instagram';
    case ScsForum = 'scs_forum';
    case Search = 'search';
    case AiAssistant = 'ai';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Friend => 'A friend or my VTC',
            self::Reddit => 'Reddit',
            self::Discord => 'Discord',
            self::Steam => 'Steam',
            self::TruckersMp => 'TruckersMP',
            self::YouTube => 'YouTube',
            self::Instagram => 'Instagram',
            self::ScsForum => 'SCS forum',
            self::Search => 'Search engine',
            self::AiAssistant => 'AI assistant',
            self::Other => 'Somewhere else',
        };
    }
}
