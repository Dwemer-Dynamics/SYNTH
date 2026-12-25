<?php

if (!function_exists('synthFalloutStatCategories')) {
    function synthFalloutStatCategories(): array
    {
        return [
            'General' => [
                'Locations Discovered',
                'Days Passed',
                'Hours Slept',
                'Hours Waiting',
                'Caps Found',
                'Most Caps Carried',
                'Junk Collected',
                'Chests Looted',
                'Magazines Found',
                'Bobbleheads Collected',
                'Speech Successes',
                'Persuasions',
                'Intimidations',
                'Stimpaks Taken',
                'RadAway Taken',
                'Chems Taken',
                'Fusion Cores Used',
                'Mysterious Stranger Visits',
            ],
            'Quest' => [
                'Quests Completed',
                'Main Quests Completed',
                'Side Quests Completed',
                'Minutemen Quests Completed',
                'Brotherhood of Steel Quests Completed',
                'Railroad Quests Completed',
                'Institute Quests Completed',
            ],
            'Combat' => [
                'People Killed',
                'Animals Killed',
                'Creatures Killed',
                'Robots Killed',
                'Synths Killed',
                'Turrets Killed',
                'Legendary Enemies Killed',
                'Critical Strikes',
                'Sneak Attacks',
                'Backstabs',
            ],
            'Crafting' => [
                'Weapon Mods Crafted',
                'Armor Mods Crafted',
                'Plants Harvested',
                'Chems Crafted',
                'Food Cooked',
                'Workshops Unlocked',
                'Items Scrapped',
                'Objects Built',
                'Supply Lines Created',
            ],
            'Crime' => [
                'Locks Picked',
                'Computers Hacked',
                'Pockets Picked',
                'Items Stolen',
                'Assaults',
                'Murders',
                'Trespasses',
            ],
        ];
    }
}

if (!function_exists('synthFalloutStatNames')) {
    function synthFalloutStatNames(): array
    {
        $names = [];
        foreach (synthFalloutStatCategories() as $categoryStats) {
            foreach ($categoryStats as $statName) {
                $names[] = $statName;
            }
        }
        return $names;
    }
}
