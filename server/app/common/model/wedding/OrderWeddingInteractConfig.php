<?php
declare(strict_types=1);

namespace app\common\model\wedding;

use app\common\model\BaseModel;

class OrderWeddingInteractConfig extends BaseModel
{
    protected $name = 'order_wedding_interact_config';
    protected $hidden = ['screen_secret'];

    public const MODE_LIVE = 'live';
    public const MODE_REHEARSAL = 'rehearsal';

    public const JOIN_PROFILE_FIRST = 'profile_first';
    public const JOIN_QUICK = 'quick_join';

    public const SKIN_RED_GOLD = 'red_gold';
    public const SKIN_CHAMPAGNE_GOLD = 'champagne_gold';
    public const SKIN_IVORY_PEARL = 'ivory_pearl';
    public const SKIN_STARRY_NAVY = 'starry_navy';
    public const SKIN_EMERALD_PALACE = 'emerald_palace';
    public const SKIN_ROSE_VELVET = 'rose_velvet';

    public const ALLOWED_SKINS = [
        self::SKIN_RED_GOLD,
        self::SKIN_CHAMPAGNE_GOLD,
        self::SKIN_IVORY_PEARL,
        self::SKIN_STARRY_NAVY,
        self::SKIN_EMERALD_PALACE,
        self::SKIN_ROSE_VELVET,
    ];
}
