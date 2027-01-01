<?php

return [
    // The row of the settings.
    'groups' => ['dues' => ['name' => 'لك وعليك', 'description' => 'قبل الموعد وعند التأخر']],
    // `when` is "اليوم", "غدًا", "بعد 3 أيام" or "أمس".
    'receivable' => ['soon' => 'لك عند :name، يستحق :when', 'late' => 'لك عند :name، كان يستحق :when'],
    'payable' => ['soon' => 'عليك لـ:name، يستحق :when', 'late' => 'عليك لـ:name، كان يستحق :when'],
];
