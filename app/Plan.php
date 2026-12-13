<?php

namespace App;

/**
 * The partner's subscription plan. Its rate limits live in config('geo.plans.<value>').
 */
enum Plan: string
{
    case Free = 'free';
    case Pro = 'pro';
}
