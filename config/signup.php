<?php

return [

    /*
     * Where new drivers come from (#8704). A link we post can carry one of these labels, for
     * example /register?from=reddit_01. Any other label is ignored and nothing is saved from it.
     * Add a label here before its link is posted: lowercase letters, digits and underscores, up
     * to 32 characters. Removing one stops new sign-ups from getting it; accounts keep theirs.
     */
    'labels' => [
        'test_01',
        'reddit_01',
        'discord_01',
        'steam_01',
        'truckersmp_01',
        'youtube_01',
        'instagram_01',
        'scs_01',
        'haulmp_01',
        'guide_01',
    ],

];
