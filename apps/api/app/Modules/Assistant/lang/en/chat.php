<?php

return [
    // When Claude leaves a card without a word.
    'here_it_is' => '{1} Here it is. Shall I save it?|[2,*] Here they are. Which ones shall I save?',
    // The title of a chat that starts with a photo and no words, and what stands for it in a copy of the data.
    'photo' => 'Photo',
    // When its line about a month has a number that is not ours.
    'insight_headline' => 'This is what stands out in the month.',
    // A message to us about something Claude wrote. Both the member and the admins read it.
    'report' => [
        'offensive' => 'Claude wrote something offensive or harmful',
        'wrong' => 'Claude wrote something wrong',
        'other' => 'About an answer of Claude',
        'claude_wrote' => 'Claude wrote:',
    ],
];
