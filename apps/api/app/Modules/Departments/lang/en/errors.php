<?php

return [
    'department_unknown' => 'This department does not exist.',
    'department_is_archived' => 'This department is archived. Bring it back to use it.',
    'department_in_use' => 'Something belongs to this department, so it cannot be deleted. Archive it instead.',
    'department_has_children' => 'This department has parts. Move or delete them first.',
    'department_parent_archived' => 'The department this is a part of is archived. Bring that one back first, or move this one.',
    'department_limit_reached' => 'There are :limit departments, and that is the most there can be.',
    'parent_unknown' => 'This department does not exist.',
    'parent_is_self' => 'A department cannot be a part of itself.',
    'parent_is_part' => 'This department is a part of another one. Choose one that is not.',
    'parent_is_archived' => 'This department is archived. Choose another one.',
    'has_parts' => 'This department has parts, so it cannot be a part itself.',
];
