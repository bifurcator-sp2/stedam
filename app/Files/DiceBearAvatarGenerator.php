<?php

namespace App\Files;

use App\Models\User;
use Composer\InstalledVersions;
use DiceBear\Avatar;
use DiceBear\Style;
use RuntimeException;

/**
 * Генерирует дефолтный аватар пользователя через DiceBear (self-hosted).
 *
 * Приоритет ролей: admin → teacher → student → default.
 * Пол: user_data.gender; если он не задан — unisex-вариант без бороды.
 * SVG хранится как есть: он маленький и масштабируется без потери качества.
 */
class DiceBearAvatarGenerator
{
    private const SIZE = 1024;

    private const ROLE_PRIORITY = ['admin', 'teacher', 'student'];

    private const STYLES = [
        'admin' => 'jonna',
        'teacher' => 'jonna',
        'student' => 'jonna-kids',
        'default' => 'jonna',
    ];

    private const CLOTHES = [
        'admin' => ['blazer', 'pinstripe', 'tie', 'turtleneck', 'shirt'],
        'teacher' => ['blazer', 'cardigan', 'knitVest', 'polo', 'shirt', 'tie', 'turtleneck', 'workVest'],
        'student' => ['hoodie', 'crew', 'jersey', 'varsity', 'dino', 'star', 'heart', 'dots', 'backpack', 'puffer', 'raglan', 'block'],
        'default' => ['crew', 'polo', 'shirt', 'turtleneck', 'cardigan', 'knitVest', 'roundCollar', 'vee', 'scoop', 'wrap'],
    ];

    /** @var array<string, array<string, list<string>>> */
    private const COLORS = [
        'admin' => [
            'background' => ['#E5E5E5', '#D4D4D4', '#F5F5F5', '#A3A3A3', '#171717'],
            'skin' => ['#FAFAFA', '#E5E5E5', '#D4D4D4', '#A3A3A3', '#737373'],
            'hair' => ['#171717', '#262626', '#404040', '#525252', '#737373', '#A3A3A3'],
            'clothes' => ['#171717', '#262626', '#404040', '#525252', '#737373', '#A3A3A3'],
            'ink' => ['#111111', '#1A1A1A', '#262626'],
            'accent' => ['#171717', '#262626', '#404040', '#525252', '#737373', '#A3A3A3'],
        ],
        'teacher' => [
            'background' => ['#E0F2FE', '#DBEAFE', '#E5E7EB', '#F1F5F9', '#FEF3C7'],
            'skin' => ['#F8D5C2', '#E8B796', '#C68642', '#8D5524', '#5C3A21', '#FFDBB4'],
            'hair' => ['#2C1B12', '#4A2C1A', '#7B4A2E', '#B06A3B', '#D9B380', '#1F2937', '#6B7280'],
            'clothes' => ['#1E3A8A', '#0F766E', '#334155', '#7C3AED', '#9A3412', '#374151'],
            'ink' => ['#111827'],
            'accent' => ['#0EA5E9', '#F97316', '#22C55E', '#8B5CF6', '#EC4899'],
        ],
        'student' => [
            'background' => ['#FCE7F3', '#DCFCE7', '#FEF3C7', '#E0F2FE', '#EDE9FE', '#FFE4E6'],
            'skin' => ['#F8D5C2', '#E8B796', '#C68642', '#8D5524', '#5C3A21', '#FFDBB4'],
            'hair' => ['#2C1B12', '#4A2C1A', '#7B4A2E', '#B06A3B', '#D9B380', '#1F2937', '#B45309', '#6B7280'],
            'clothes' => ['#F97316', '#06B6D4', '#8B5CF6', '#22C55E', '#EC4899', '#FACC15', '#3B82F6'],
            'ink' => ['#111827'],
            'accent' => ['#0EA5E9', '#F97316', '#22C55E', '#8B5CF6', '#EC4899'],
        ],
        'default' => [
            'background' => ['#F1F5F9', '#E2E8F0', '#E0F2FE', '#FCE7F3', '#DCFCE7', '#EEF2FF'],
            'skin' => ['#F8D5C2', '#E8B796', '#C68642', '#8D5524', '#5C3A21', '#FFDBB4'],
            'hair' => ['#2C1B12', '#4A2C1A', '#7B4A2E', '#B06A3B', '#D9B380', '#1F2937', '#6B7280'],
            'clothes' => ['#64748B', '#94A3B8', '#0EA5E9', '#14B8A6', '#A855F7', '#F59E0B'],
            'ink' => ['#111827'],
            'accent' => ['#0EA5E9', '#F97316', '#22C55E', '#8B5CF6', '#EC4899'],
        ],
    ];

    /** @var array<string, array<string, list<string>>> */
    private const HAIR = [
        'adult' => [
            'male' => ['buzz', 'crop', 'fade', 'quiff', 'sidePart', 'undercut', 'mop', 'shag', 'curtains', 'highTop', 'afro', 'locs', 'cornrows', 'bald', 'receding', 'swoop', 'curly', 'fringe', 'curls', 'wavy'],
            'female' => ['bob', 'bobPart', 'boxBraids', 'braid', 'coiledKnots', 'curlyBob', 'halfUp', 'long', 'lowBun', 'ponytail', 'puffs', 'spaceBuns', 'topKnot', 'twinBraids', 'wavy', 'fringe', 'curls'],
            'unknown' => ['bob', 'bobPart', 'boxBraids', 'braid', 'coiledKnots', 'curlyBob', 'halfUp', 'long', 'lowBun', 'ponytail', 'puffs', 'spaceBuns', 'topKnot', 'twinBraids', 'wavy', 'fringe', 'curls', 'buzz', 'crop', 'fade', 'quiff', 'sidePart', 'undercut', 'mop', 'shag', 'curtains', 'highTop', 'afro', 'locs', 'cornrows', 'bald', 'receding', 'swoop', 'curly'],
        ],
        'kids' => [
            'male' => ['buzz', 'crop', 'fade', 'mop', 'shag', 'curls', 'curly', 'cowlick', 'sidePart', 'swoop', 'curtains', 'highTop', 'afro', 'locs', 'cornrows', 'cap', 'helmet', 'capBack'],
            'female' => ['bob', 'bobPart', 'bowBand', 'braid', 'clips', 'curlyBob', 'lowPigtails', 'pigtails', 'ponytail', 'puffs', 'spaceBuns', 'topKnot', 'twinBraids', 'wavy', 'fringe', 'long', 'curls', 'headband', 'headscarf', 'headwrap', 'sunHat'],
            'unknown' => ['bob', 'bobPart', 'bowBand', 'braid', 'clips', 'curlyBob', 'lowPigtails', 'pigtails', 'ponytail', 'puffs', 'spaceBuns', 'topKnot', 'twinBraids', 'wavy', 'fringe', 'long', 'curls', 'headband', 'headscarf', 'headwrap', 'sunHat', 'buzz', 'crop', 'fade', 'mop', 'shag', 'curly', 'cowlick', 'sidePart', 'swoop', 'curtains', 'highTop', 'afro', 'locs', 'cornrows', 'cap', 'helmet', 'capBack'],
        ],
    ];

    private const FACIAL_HAIR = ['chinCurtain', 'circle', 'full', 'goatee', 'long', 'mustache', 'mustacheGoatee', 'walrus'];

    /**
     * @param  string|null  $seed  Явный seed для тестов/предпросмотра. В обычной
     *                             работе не передаётся: каждый вызов получает
     *                             новый случайный seed.
     */
    public function generate(User $user, ?string $gender = null, ?string $seed = null): string
    {
        $role = $this->roleFor($user);
        $gender = $this->genderFor($gender);
        $styleName = self::STYLES[$role];

        $options = [
            'seed' => $seed ?? bin2hex(random_bytes(16)),
            'size' => self::SIZE,
            'idRandomization' => false,
            'backgroundColor' => self::COLORS[$role]['background'],
            'backgroundColorFill' => 'solid',
            'clothesVariant' => self::CLOTHES[$role],
            'clothesProbability' => 100,
            'hairProbability' => 100,
            'hairVariant' => $this->hairFor($role, $gender),
            'skinColor' => self::COLORS[$role]['skin'],
            'hairColor' => self::COLORS[$role]['hair'],
            'clothesColor' => self::COLORS[$role]['clothes'],
            'inkColor' => self::COLORS[$role]['ink'],
            'accentColor' => self::COLORS[$role]['accent'],
        ];

        if ($styleName === 'jonna') {
            $options['facialHairProbability'] = $gender === 'male' ? 100 : 0;

            if ($gender === 'male') {
                $options['facialHairVariant'] = self::FACIAL_HAIR;
            }
        }

        // Администратор — строго чёрно-белый, без украшений и с очками
        // в части случаев: так он визуально отличается от цветных ролей.
        if ($role === 'admin') {
            $gray = self::COLORS['admin']['hair'];
            $options['glassesColor'] = $gray;
            $options['earringsColor'] = $gray;
            $options['headwearColor'] = $gray;
            $options['hearingAidColor'] = $gray;
            $options['earringsProbability'] = 0;
            $options['glassesProbability'] = 30;
        }

        $svg = (string) new Avatar($this->style($styleName), $options);

        if ($role === 'admin') {
            $svg = $this->grayscale($svg);
        }

        return $svg;
    }

    /**
     * В некоторых стилях есть жёстко заданные цвета (например, белок глаз),
     * которые не покрываются опциями. Для admin доводим все цвета до серого.
     */
    private function grayscale(string $svg): string
    {
        return preg_replace_callback(
            '/#[0-9a-fA-F]{6}\b/',
            static function (array $matches): string {
                $red = hexdec(substr($matches[0], 1, 2));
                $green = hexdec(substr($matches[0], 3, 2));
                $blue = hexdec(substr($matches[0], 5, 2));
                $gray = (int) round(0.299 * $red + 0.587 * $green + 0.114 * $blue);

                return sprintf('#%02x%02x%02x', $gray, $gray, $gray);
            },
            $svg,
        ) ?? $svg;
    }

    private function roleFor(User $user): string
    {
        foreach (self::ROLE_PRIORITY as $role) {
            if ($user->hasRole($role)) {
                return $role;
            }
        }

        return 'default';
    }

    private function genderFor(?string $gender): string
    {
        return in_array($gender, ['male', 'female'], true) ? $gender : 'unknown';
    }

    /**
     * @return list<string>
     */
    private function hairFor(string $role, string $gender): array
    {
        $family = self::STYLES[$role] === 'jonna-kids' ? 'kids' : 'adult';

        return self::HAIR[$family][$gender];
    }

    private function style(string $name): Style
    {
        $basePath = InstalledVersions::getInstallPath('dicebear/styles');

        if (! is_string($basePath)) {
            throw new RuntimeException('Пакет dicebear/styles не установлен.');
        }

        $path = $basePath.'/src/'.$name.'.json';

        if (! is_file($path)) {
            throw new RuntimeException("Стиль DiceBear {$name} не найден.");
        }

        return Style::fromJson((string) file_get_contents($path));
    }
}
