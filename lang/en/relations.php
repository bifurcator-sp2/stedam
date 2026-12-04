<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| User relations (Community section)
|--------------------------------------------------------------------------
|
| Texts shown in the profile section that lists user relations.
| The key is a functional view from Domain\Community\ValueObjects\RelationView,
| the same value as the `relation` query parameter of GET /users.
|
| For every view:
|   - label       — section heading, "whom I see";
|   - description — who those people are and who I am to them.
|
| School hierarchy: a student is subordinate to a teacher and a parent,
| a teacher is an employee of a methodologist, a methodologist is an
| employee of a headteacher.
|
*/

return [

    'studentsOfTeacher' => [
        'label' => 'Students',
        'description' => 'Students enrolled with me as their teacher (role "Student").',
    ],

    'teachersOfStudent' => [
        'label' => 'Teachers',
        'description' => 'Teachers (role "Teacher") whom I attend as a student.',
    ],

    'childrenOfParent' => [
        'label' => 'Children',
        'description' => 'Children enrolled with me as their parent.',
    ],

    'parentsOfChild' => [
        'label' => 'Parents',
        'description' => 'Users with the "Parent" role registered as my parents.',
    ],

    'teachersOfMethodologist' => [
        'label' => 'Employees - Teachers',
        'description' => 'Teachers whose methodologist I am.',
    ],

    'methodologistsOfTeacher' => [
        'label' => 'Heads - Methodologists',
        'description' => 'Methodologists who manage me.',
    ],

    'methodologistsOfHeadteacher' => [
        'label' => 'Employees - Methodologists',
        'description' => 'Methodologists whose headteacher I am.',
    ],

    'headteachersOfMethodologist' => [
        'label' => 'Heads - Headteachers',
        'description' => 'Headteachers who manage me.',
    ],

];
