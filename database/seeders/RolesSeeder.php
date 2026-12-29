<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;

class RolesSeeder extends Seeder
{
    public function run(): void
    {
        $roles = [
            [
                'name' => 'admin',
                'ru' => 'Администратор',
                'en' => 'Administrator',
                'description_ru' => 'Полный доступ к платформе: пользователи, роли и настройки.',
                'description_en' => 'Full platform access: users, roles, and settings.',
            ],
            [
                'name' => 'platform',
                'ru' => 'Платформа',
                'en' => 'Platform',
                'description_ru' => 'Сотрудник платформы: управляет платформенными курсами.',
                'description_en' => 'Platform staff: manages platform courses.',
            ],
            [
                'name' => 'student',
                'ru' => 'Ученик',
                'en' => 'Student',
                'description_ru' => 'Учится на курсах и выполняет задания.',
                'description_en' => 'Learns in courses and completes assignments.',
            ],
            [
                'name' => 'teacher',
                'ru' => 'Учитель',
                'en' => 'Teacher',
                'description_ru' => 'Создаёт курсы, ведёт учеников и проверяет работы.',
                'description_en' => 'Creates courses, teaches students, and checks submissions.',
            ],
            [
                'name' => 'parent',
                'ru' => 'Родитель',
                'en' => 'Parent',
                'description_ru' => 'Следит за успехами своих детей.',
                'description_en' => "Follows their children's progress.",
            ],
            [
                'name' => 'methodologist',
                'ru' => 'Методист',
                'en' => 'Methodologist',
                'description_ru' => 'Разрабатывает программы обучения и курирует учителей.',
                'description_en' => 'Develops curricula and supervises teachers.',
            ],
            [
                'name' => 'headteacher',
                'ru' => 'Завуч',
                'en' => 'Head Teacher',
                'description_ru' => 'Организует учебный процесс и контролирует методистов.',
                'description_en' => 'Organizes the learning process and oversees methodologists.',
            ],
        ];

        foreach ($roles as $data) {
            $role = Role::firstOrCreate(
                ['name' => $data['name'], 'guard_name' => 'web']
            );

            foreach (['ru', 'en'] as $locale) {
                $translation = $role->translations()->firstOrNew(['locale' => $locale]);
                $translation->label = $data[$locale];

                // Заполняем только отсутствующее описание,
                // чтобы не затирать уже заданные (в т.ч. через админку) значения.
                if (blank($translation->description)) {
                    $translation->description = $data['description_' . $locale];
                }

                $translation->save();
            }
        }
    }
}
