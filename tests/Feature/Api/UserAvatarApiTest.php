<?php

declare(strict_types=1);

use App\Enums\FilePurpose;
use App\Files\AvatarResolver;
use App\Files\DiceBearAvatarGenerator;
use App\Jobs\Avatars\RegenerateUserAvatarsJob;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Laravel\Facades\Image;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'file-sets.temp_disk' => 'public',
        'file-sets.store_disk' => 's3_public',
        'file-sets.url_resolver' => 's3_public',
    ]);

    Storage::fake('public');
    Storage::fake('s3_public');
});

function avatarAdminForTest(): User
{
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

    $admin = User::factory()->create();
    $admin->assignRole('admin');

    return $admin;
}

function avatarUserForTest(string $role, ?string $gender = null): User
{
    Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);

    $user = User::factory()->create();
    $user->assignRole($role);

    if ($gender !== null) {
        $user->userData()->create(['gender' => $gender]);
    }

    return $user;
}

it('загружает аватар себе, режет 1024/256 и отдаёт его в user-data', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $response = $this->post('/api/user/avatar', [
        'avatar' => UploadedFile::fake()->image('avatar.jpg', 1200, 1200),
    ], ['Accept' => 'application/json']);

    $response->assertOk()
        ->assertJsonPath('user_id', $user->id)
        ->assertJsonStructure(['avatar' => ['url', 'thumbnail']]);

    $fileSet = $user->fileSet(FilePurpose::Avatar);
    $images = $fileSet->imageList();

    expect($images)->toHaveCount(1);

    $original = $images[0]['original'];
    $thumbnail = $images[0]['thumbnail'];
    $dir = $fileSet->storeDir();

    $disk = Storage::disk('s3_public');

    expect($disk->exists("{$dir}/{$original}"))->toBeTrue()
        ->and($disk->exists("{$dir}/{$thumbnail}"))->toBeTrue()
        ->and($thumbnail)->toStartWith('thumb_');

    $full = Image::decode($disk->get("{$dir}/{$original}"));
    $icon = Image::decode($disk->get("{$dir}/{$thumbnail}"));

    expect($full->width())->toBe(1024)
        ->and($full->height())->toBe(1024)
        ->and($icon->width())->toBe(256)
        ->and($icon->height())->toBe(256);

    $stored = $fileSet->storedImages()[0];

    expect($response->json('avatar.url'))->toBe($stored['url'])
        ->and($response->json('avatar.thumbnail'))->toBe($stored['thumbnail']);

    $this->getJson('/api/user-data')
        ->assertOk()
        ->assertJsonPath('avatar.url', $stored['url'])
        ->assertJsonPath('avatar.thumbnail', $stored['thumbnail']);
});

it('заменяет прежний аватар и удаляет его файлы', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->post('/api/user/avatar', [
        'avatar' => UploadedFile::fake()->image('first.jpg', 1200, 1200),
    ], ['Accept' => 'application/json'])->assertOk();

    $fileSet = $user->fileSet(FilePurpose::Avatar);
    $first = $fileSet->imageList()[0];
    $dir = $fileSet->storeDir();
    $disk = Storage::disk('s3_public');

    expect($disk->exists("{$dir}/{$first['original']}"))->toBeTrue();

    $this->post('/api/user/avatar', [
        'avatar' => UploadedFile::fake()->image('second.jpg', 1200, 1200),
    ], ['Accept' => 'application/json'])->assertOk();

    $images = $user->fileSet(FilePurpose::Avatar)->imageList();

    expect($images)->toHaveCount(1)
        ->and($images[0]['original'])->not->toBe($first['original']);

    expect($disk->exists("{$dir}/{$first['original']}"))->toBeFalse()
        ->and($disk->exists("{$dir}/{$first['thumbnail']}"))->toBeFalse()
        ->and($disk->exists("{$dir}/{$images[0]['original']}"))->toBeTrue();
});

it('удаляет свой аватар, а при следующем user-data создаёт дефолтный', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->post('/api/user/avatar', [
        'avatar' => UploadedFile::fake()->image('avatar.jpg', 1200, 1200),
    ], ['Accept' => 'application/json'])->assertOk();

    $fileSet = $user->fileSet(FilePurpose::Avatar);
    $original = $fileSet->imageList()[0]['original'];
    $dir = $fileSet->storeDir();
    $disk = Storage::disk('s3_public');

    $this->deleteJson('/api/user/avatar')
        ->assertOk()
        ->assertJsonPath('avatar', null);

    expect($user->fileSet(FilePurpose::Avatar)->imageList())->toBeEmpty()
        ->and($disk->exists("{$dir}/{$original}"))->toBeFalse();

    $this->getJson('/api/user-data')
        ->assertOk()
        ->assertJsonStructure(['avatar' => ['url', 'thumbnail']]);

    $images = $user->fileSet(FilePurpose::Avatar)->imageList();

    expect($images)->toHaveCount(1)
        ->and($disk->get("{$dir}/{$images[0]['original']}"))->toStartWith('<svg');
});

it('администратор загружает и удаляет аватар другому пользователю', function () {
    $admin = avatarAdminForTest();
    $target = User::factory()->create();
    Sanctum::actingAs($admin);

    $this->post('/api/user/avatar', [
        'avatar' => UploadedFile::fake()->image('avatar.png', 900, 900),
        'user_id' => $target->id,
    ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('user_id', $target->id)
        ->assertJsonStructure(['avatar' => ['url', 'thumbnail']]);

    expect($target->findFileSet(FilePurpose::Avatar))->not->toBeNull()
        ->and($admin->findFileSet(FilePurpose::Avatar))->toBeNull();

    $this->deleteJson('/api/user/avatar', ['user_id' => $target->id])
        ->assertOk()
        ->assertJsonPath('user_id', $target->id)
        ->assertJsonPath('avatar', null);

    expect($target->fileSet(FilePurpose::Avatar)->imageList())->toBeEmpty();
});

it('не даёт обычному пользователю менять чужой аватар', function () {
    $admin = avatarAdminForTest();
    $target = User::factory()->create();
    $other = User::factory()->create();

    Sanctum::actingAs($admin);

    $this->post('/api/user/avatar', [
        'avatar' => UploadedFile::fake()->image('avatar.jpg', 1200, 1200),
        'user_id' => $target->id,
    ], ['Accept' => 'application/json'])->assertOk();

    $before = $target->fileSet(FilePurpose::Avatar)->imageList();

    Sanctum::actingAs($other);

    $this->post('/api/user/avatar', [
        'avatar' => UploadedFile::fake()->image('hack.jpg', 1200, 1200),
        'user_id' => $target->id,
    ], ['Accept' => 'application/json'])->assertForbidden();

    $this->deleteJson('/api/user/avatar', ['user_id' => $target->id])
        ->assertForbidden();

    expect($target->fileSet(FilePurpose::Avatar)->imageList())->toBe($before);
});

it('не даёт трогать чужой аватар через общий files API', function () {
    $admin = avatarAdminForTest();
    $target = User::factory()->create();
    $other = User::factory()->create();

    Sanctum::actingAs($admin);

    $response = $this->post('/api/user/avatar', [
        'avatar' => UploadedFile::fake()->image('avatar.jpg', 1200, 1200),
        'user_id' => $target->id,
    ], ['Accept' => 'application/json'])->assertOk();

    $url = $response->json('avatar.url');
    $before = $target->fileSet(FilePurpose::Avatar)->imageList();

    Sanctum::actingAs($other);

    $this->getJson("/api/files/preload/user/{$target->id}?purpose=avatar")
        ->assertForbidden();

    $this->post("/api/files/preload/user/{$target->id}?purpose=avatar", [], ['Accept' => 'application/json'])
        ->assertForbidden();

    $this->deleteJson("/api/files/preload/user/{$target->id}?purpose=avatar", ['url' => $url])
        ->assertForbidden();

    expect($target->fileSet(FilePurpose::Avatar)->imageList())->toBe($before);

    Sanctum::actingAs($admin);

    $this->getJson("/api/files/preload/user/{$target->id}?purpose=avatar")
        ->assertOk();
});

it('генерирует дефолтный SVG-аватар при получении user-data', function () {
    $user = avatarUserForTest('student', 'male');
    Sanctum::actingAs($user);

    expect($user->findFileSet(FilePurpose::Avatar))->toBeNull();

    $this->getJson('/api/user-data')
        ->assertOk()
        ->assertJsonStructure(['avatar' => ['url', 'thumbnail']]);

    $fileSet = $user->fileSet(FilePurpose::Avatar);
    $images = $fileSet->imageList();

    expect($images)->toHaveCount(1);

    $dir = $fileSet->storeDir();
    $disk = Storage::disk('s3_public');
    $full = $disk->get("{$dir}/{$images[0]['original']}");
    $icon = $disk->get("{$dir}/{$images[0]['thumbnail']}");

    expect($full)->toStartWith('<svg')
        ->and($full)->toBe($icon)
        ->and($full)->toContain('<dc:title>Jonna Kids</dc:title>');

    $stored = $fileSet->storedImages()[0];

    $this->getJson('/api/user-data')
        ->assertOk()
        ->assertJsonPath('avatar.url', $stored['url'])
        ->assertJsonPath('avatar.thumbnail', $stored['thumbnail']);

    expect($user->fileSet(FilePurpose::Avatar)->imageList())->toHaveCount(1);
});

it('выбирает стиль по старшинству ролей: teacher важнее student', function () {
    $user = avatarUserForTest('student');
    Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);
    $user->assignRole('teacher');
    Sanctum::actingAs($user);

    $this->getJson('/api/user-data')->assertOk();

    $fileSet = $user->fileSet(FilePurpose::Avatar);
    $svg = Storage::disk('s3_public')->get(
        $fileSet->storeDir().'/'.$fileSet->imageList()[0]['original']
    );

    expect($svg)->toContain('<dc:title>Jonna</dc:title>');
    expect($svg)->not->toContain('<dc:title>Jonna Kids</dc:title>');
});

it('выбирает admin-аватар при наличии роли admin и делает его серым', function () {
    $user = avatarUserForTest('student');
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $user->assignRole('admin');
    Sanctum::actingAs($user);

    $this->getJson('/api/user-data')->assertOk();

    $fileSet = $user->fileSet(FilePurpose::Avatar);
    $svg = Storage::disk('s3_public')->get(
        $fileSet->storeDir().'/'.$fileSet->imageList()[0]['original']
    );

    expect($svg)->toContain('<dc:title>Jonna</dc:title>');

    preg_match_all('/#[0-9a-f]{6}/i', $svg, $matches);

    foreach (array_unique($matches[0]) as $hex) {
        $red = hexdec(substr($hex, 1, 2));
        $green = hexdec(substr($hex, 3, 2));
        $blue = hexdec(substr($hex, 5, 2));

        expect($red)->toBe($green)->and($green)->toBe($blue);
    }
});

it('учитывает пол при генерации дефолтного аватара', function () {
    $user = avatarUserForTest('teacher');
    $generator = app(DiceBearAvatarGenerator::class);

    $male = $generator->generate($user, 'male', 'fixed-seed');
    $female = $generator->generate($user, 'female', 'fixed-seed');
    $unknown = $generator->generate($user, null, 'fixed-seed');

    expect($male)->toStartWith('<svg');
    expect($female)->toStartWith('<svg');
    expect($unknown)->toStartWith('<svg');
    expect($female)->not->toBe($male);
});

it('не меняет аватар, пока он занят другим изменением', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $lock = Cache::lock(AvatarResolver::lockKey($user), 10);
    expect($lock->get())->toBeTrue();

    try {
        $this->deleteJson('/api/user/avatar')->assertStatus(409);
    } finally {
        $lock->release();
    }
});

it('не накапливает старые аватары в S3 и файлы в temp', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $tempDisk = Storage::disk('public');
    $storeDisk = Storage::disk('s3_public');

    $assertSingleAvatar = function () use ($user, $storeDisk, $tempDisk): void {
        $fileSet = $user->fileSet(FilePurpose::Avatar);

        expect($fileSet->imageList())->toHaveCount(1);
        expect($storeDisk->allFiles($fileSet->storeDir()))->toHaveCount(2);
        expect($tempDisk->allFiles())->toBeEmpty();
    };

    $this->getJson('/api/user-data')
        ->assertOk()
        ->assertJsonStructure(['avatar' => ['url', 'thumbnail']]);

    $assertSingleAvatar();

    $fileSet = $user->fileSet(FilePurpose::Avatar);
    $dir = $fileSet->storeDir();
    $before = $storeDisk->allFiles($dir);

    $this->post('/api/user/avatar', [
        'avatar' => UploadedFile::fake()->image('first.jpg', 1200, 1200),
    ], ['Accept' => 'application/json'])->assertOk();

    $assertSingleAvatar();
    expect(array_intersect($before, $storeDisk->allFiles($dir)))->toBeEmpty();

    $before = $storeDisk->allFiles($dir);

    $this->post('/api/user/avatar', [
        'avatar' => UploadedFile::fake()->image('second.png', 900, 900),
    ], ['Accept' => 'application/json'])->assertOk();

    $assertSingleAvatar();
    expect(array_intersect($before, $storeDisk->allFiles($dir)))->toBeEmpty();

    $before = $storeDisk->allFiles($dir);

    $this->postJson('/api/user/avatar/regenerate')->assertOk();

    $assertSingleAvatar();
    expect(array_intersect($before, $storeDisk->allFiles($dir)))->toBeEmpty();

    $before = $storeDisk->allFiles($dir);

    $this->post('/api/user/avatar', [
        'avatar' => UploadedFile::fake()->image('third.jpg', 800, 800),
    ], ['Accept' => 'application/json'])->assertOk();

    $assertSingleAvatar();
    expect(array_intersect($before, $storeDisk->allFiles($dir)))->toBeEmpty();

    $this->deleteJson('/api/user/avatar')->assertOk();

    expect($user->fileSet(FilePurpose::Avatar)->imageList())->toBeEmpty();
    expect($storeDisk->allFiles($dir))->toBeEmpty();
    expect($tempDisk->allFiles())->toBeEmpty();
});

it('генерирует новый случайный аватар при каждом regenerate', function () {
    $user = avatarUserForTest('teacher', 'female');
    Sanctum::actingAs($user);

    $first = $this->postJson('/api/user/avatar/regenerate')
        ->assertOk()
        ->json('avatar.url');

    $second = $this->postJson('/api/user/avatar/regenerate')
        ->assertOk()
        ->json('avatar.url');

    expect($second)->not->toBe($first);
});

it('принудительно пересоздаёт свой аватар по текущим ролям', function () {
    $user = avatarUserForTest('student', 'male');
    Sanctum::actingAs($user);

    $this->getJson('/api/user-data')->assertOk();

    $fileSet = $user->fileSet(FilePurpose::Avatar);
    $before = $fileSet->imageList()[0];
    $dir = $fileSet->storeDir();
    $beforeSvg = Storage::disk('s3_public')->get("{$dir}/{$before['original']}");

    expect($beforeSvg)->toContain('<dc:title>Jonna Kids</dc:title>');

    Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);
    $user->assignRole('teacher');

    $this->postJson('/api/user/avatar/regenerate')
        ->assertOk()
        ->assertJsonPath('user_id', $user->id)
        ->assertJsonStructure(['avatar' => ['url', 'thumbnail']]);

    $fileSet = $user->fileSet(FilePurpose::Avatar);
    $after = $fileSet->imageList()[0];
    $afterSvg = Storage::disk('s3_public')->get("{$dir}/{$after['original']}");

    expect($after['original'])->not->toBe($before['original']);
    expect($afterSvg)->toContain('<dc:title>Jonna</dc:title>');
    expect($afterSvg)->not->toContain('<dc:title>Jonna Kids</dc:title>');
    expect(Storage::disk('s3_public')->exists("{$dir}/{$before['original']}"))->toBeFalse();
});

it('принудительно пересоздаёт аватар, даже если загружен свой', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $upload = $this->post('/api/user/avatar', [
        'avatar' => UploadedFile::fake()->image('avatar.jpg', 1200, 1200),
    ], ['Accept' => 'application/json'])->assertOk();

    $customUrl = $upload->json('avatar.url');

    $response = $this->postJson('/api/user/avatar/regenerate')
        ->assertOk()
        ->assertJsonStructure(['avatar' => ['url', 'thumbnail']]);

    $fileSet = $user->fileSet(FilePurpose::Avatar);
    $image = $fileSet->imageList()[0];
    $svg = Storage::disk('s3_public')->get("{$fileSet->storeDir()}/{$image['original']}");

    expect($response->json('avatar.url'))->not->toBe($customUrl);
    expect($svg)->toStartWith('<svg');
});

it('не даёт обычному пользователю пересоздать чужой аватар', function () {
    $target = avatarUserForTest('student');
    $other = User::factory()->create();
    Sanctum::actingAs($other);

    $this->postJson('/api/user/avatar/regenerate', ['user_id' => $target->id])
        ->assertForbidden();

    expect($target->findFileSet(FilePurpose::Avatar))->toBeNull();
});

it('администратор пересоздаёт аватар другому пользователю', function () {
    $admin = avatarAdminForTest();
    $target = avatarUserForTest('student', 'female');
    Sanctum::actingAs($admin);

    $this->postJson('/api/user/avatar/regenerate', ['user_id' => $target->id])
        ->assertOk()
        ->assertJsonPath('user_id', $target->id)
        ->assertJsonStructure(['avatar' => ['url', 'thumbnail']]);

    $fileSet = $target->fileSet(FilePurpose::Avatar);
    $svg = Storage::disk('s3_public')->get(
        $fileSet->storeDir().'/'.$fileSet->imageList()[0]['original']
    );

    expect($svg)->toContain('<dc:title>Jonna Kids</dc:title>');
    expect($admin->findFileSet(FilePurpose::Avatar))->toBeNull();
});

it('администратор может запустить пересоздание аватаров всех пользователей', function () {
    Queue::fake();

    $admin = avatarAdminForTest();
    $users = User::factory()->count(2)->create();
    Sanctum::actingAs($admin);

    $this->postJson('/api/user/avatar/regenerate-all')
        ->assertStatus(202)
        ->assertJsonPath('queued', true)
        ->assertJsonPath('users', 3);

    Queue::assertPushed(RegenerateUserAvatarsJob::class, function (RegenerateUserAvatarsJob $job) use ($admin, $users): bool {
        return in_array($admin->id, $job->userIds, true)
            && $users->every(fn (User $user): bool => in_array($user->id, $job->userIds, true));
    });
});

it('не даёт обычному пользователю запустить пересоздание всех аватаров', function () {
    Queue::fake();

    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->postJson('/api/user/avatar/regenerate-all')->assertForbidden();

    Queue::assertNothingPushed();
});

it('job пересоздаёт аватары из списка пользователей', function () {
    $user = avatarUserForTest('student', 'male');
    Sanctum::actingAs($user);

    $this->getJson('/api/user-data')->assertOk();

    $fileSet = $user->fileSet(FilePurpose::Avatar);
    $before = $fileSet->imageList()[0]['original'];

    Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);
    $user->assignRole('teacher');

    (new RegenerateUserAvatarsJob([$user->id]))->handle(app(AvatarResolver::class));

    $fileSet = $user->fileSet(FilePurpose::Avatar);
    $after = $fileSet->imageList()[0]['original'];
    $svg = Storage::disk('s3_public')->get("{$fileSet->storeDir()}/{$after}");

    expect($after)->not->toBe($before);
    expect($svg)->toContain('<dc:title>Jonna</dc:title>');
});

it('отклоняет файл, который не является изображением', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->post('/api/user/avatar', [
        'avatar' => UploadedFile::fake()->create('avatar.pdf', 100, 'application/pdf'),
    ], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('avatar');
});

it('требует авторизацию', function () {
    $this->postJson('/api/user/avatar')->assertUnauthorized();
});
