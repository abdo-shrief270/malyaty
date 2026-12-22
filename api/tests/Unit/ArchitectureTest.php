<?php

arch()->preset()->php();

arch()->preset()->security();

arch('no debugging calls are left in the code')
    ->expect(['dd', 'dump', 'ray', 'var_dump'])
    ->not->toBeUsed();
