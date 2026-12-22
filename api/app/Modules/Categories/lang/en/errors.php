<?php

return [
    'system_category_is_fixed' => 'The app uses this category itself. You can change its name and its looks, nothing else.',
    'category_has_children' => 'This category has categories inside it. Move or delete them first.',
    'category_in_use' => 'This category is in use. Archive it instead: what is recorded in it stays.',
    'category_kind_in_use' => 'This category is in use, so it cannot change between income and expense.',
    'category_parent_archived' => 'The category it belongs to is archived. Restore that one first, or move this one.',
    'category_limit_reached' => 'This workspace has the most categories it can have (:limit). Delete the ones you do not use.',
    'parent_unknown' => 'This category does not exist in this workspace.',
    'parent_is_child' => 'Categories have two levels. Choose a category that is not inside another one.',
    'parent_is_self' => 'A category cannot be inside itself.',
    'parent_is_archived' => 'This category is archived.',
    'parent_of_children' => 'This category has categories inside it, so it cannot go inside another one.',
    'parent_of_other_kind' => 'An income category cannot go inside an expense category, nor the other way around.',
    'kind_of_parent' => 'A category has the same type as the one it is inside.',
    'budget_group_of_income' => 'Only expense categories have a budget group.',
    'order_incomplete' => 'The list must name every category of the group once. Reload the list and try again.',
    'tag_exists' => 'There is a tag with this name already.',
    'tags_unknown' => 'One of these tags does not exist in this workspace.',
];
