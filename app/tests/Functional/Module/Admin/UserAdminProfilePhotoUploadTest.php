<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\User;
use App\Module\Admin\DTO\UserProfileDTO;
use App\Tests\_fixtures\ProfilePhotoFixture;
use Doctrine\ORM\EntityManagerInterface;

beforeEach(function (): void {
    $this->client = static::createClient();
    $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
    $this->admin = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'admin@whoisooo.app']);
    $this->target = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'user@whoisooo.app']);

    expect($this->admin)->toBeInstanceOf(User::class)
        ->and($this->target)->toBeInstanceOf(User::class);

    $this->originalProfileImageUrl = $this->target->profileImageUrl;

    $this->client->loginUser($this->admin);
});

afterEach(function (): void {
    if (isset($this->storedPhotoPath) && is_file($this->storedPhotoPath)) {
        unlink($this->storedPhotoPath);
    }

    $target = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'user@whoisooo.app']);
    if ($target instanceof User) {
        $target->profileImageUrl = $this->originalProfileImageUrl;
        $this->entityManager->flush();
    }

    ProfilePhotoFixture::cleanup();
});

it('shows the photo limit and the browser check on the admin user edit form', function (): void {
    $crawler = $this->client->request('GET', sprintf('/app/dashboard/my-organization/%s/edit', $this->target->id->toString()));
    $input = $crawler->filter('input[name="User[profileImageUrl][file]"]');
    $help = $crawler->filterXPath('//div[contains(concat(" ", normalize-space(@class), " "), " form-widget ")][.//input[@name="User[profileImageUrl][file]"]]//small[contains(concat(" ", normalize-space(@class), " "), " form-help ")]');

    expect($help->text())->toBe('JPEG, PNG or WebP. Max 15 MB.')
        ->and($input->attr('data-controller'))->toBe('photo-size-limit')
        ->and($input->attr('data-action'))->toBe('change->photo-size-limit#check:capture')
        ->and($input->attr('data-photo-size-limit-max-bytes-value'))->toBe((string) UserProfileDTO::PROFILE_IMAGE_MAX_BYTES)
        ->and($input->attr('data-photo-size-limit-message-value'))->toBe('This photo is too large. The maximum size is 15 MB.');
});

it('names the limit when the whole admin request is too large', function (): void {
    $firstNameBefore = $this->target->firstName;
    $profileImageUrlBefore = $this->target->profileImageUrl;
    $crawler = $this->client->request('GET', sprintf('/app/dashboard/my-organization/%s/edit', $this->target->id->toString()));
    $form = $crawler->selectButton('saveAndReturn')->form();
    $form['User[firstName]'] = 'This name is not saved';
    $this->client->submit($form, [], ['CONTENT_LENGTH' => 21_000_000]);

    $this->entityManager->clear();
    $reloadedUser = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'user@whoisooo.app']);
    $message = 'Nothing was saved because the photo is larger than 15 MB. Choose a smaller photo and make your changes again.';

    expect($this->client->getResponse()->getStatusCode())->toBe(422)
        ->and($this->client->getCrawler()->filter('.global-invalid-feedback')->text())->toBe($message)
        ->and(substr_count($this->client->getCrawler()->filter('body')->text(), $message))->toBe(1)
        ->and($this->client->getResponse()->getContent())->not->toContain('The uploaded file was too large')
        ->and($reloadedUser->firstName)->toBe($firstNameBefore)
        ->and($reloadedUser->profileImageUrl)->toBe($profileImageUrlBefore);
});

it('rejects an oversized photo on the admin user edit form with the limit message', function (): void {
    $profileImageUrlBefore = $this->target->profileImageUrl;
    $crawler = $this->client->request('GET', sprintf('/app/dashboard/my-organization/%s/edit', $this->target->id->toString()));
    $form = $crawler->selectButton('saveAndReturn')->form();
    $oversizedProfilePhoto = ProfilePhotoFixture::jpegOfSize(16_000_000);
    $form['User[profileImageUrl][file]']->upload($oversizedProfilePhoto);
    $this->client->submit($form);

    $this->entityManager->clear();
    $reloadedUser = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'user@whoisooo.app']);
    $content = $this->client->getResponse()->getContent();

    expect($this->client->getResponse()->getStatusCode())->toBe(422)
        ->and(substr_count($this->client->getCrawler()->filter('body')->text(), 'This photo is too large. The maximum size is 15 MB.'))->toBe(1)
        ->and($content)->not->toContain('Allowed maximum size')
        ->and($reloadedUser)->toBeInstanceOf(User::class)
        ->and($reloadedUser->profileImageUrl)->toBe($profileImageUrlBefore);
});

it('stores a photo uploaded by an admin downscaled and without EXIF', function (): void {
    $crawler = $this->client->request('GET', sprintf('/app/dashboard/my-organization/%s/edit', $this->target->id->toString()));
    $form = $crawler->selectButton('saveAndReturn')->form();
    $form['User[profileImageUrl][file]']->upload(ProfilePhotoFixture::withExif(ProfilePhotoFixture::jpeg(1600, 1200), 1));
    $this->client->submit($form);

    $this->entityManager->clear();
    $reloadedUser = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'user@whoisooo.app']);
    $this->storedPhotoPath = sprintf(
        '%s/public/uploads/profile_images/%s',
        static::getContainer()->getParameter('kernel.project_dir'),
        $reloadedUser->profileImageUrl,
    );
    $size = getimagesize($this->storedPhotoPath);

    expect($this->client->getResponse()->isRedirection())->toBeTrue()
        ->and($reloadedUser)->toBeInstanceOf(User::class)
        ->and($size[0])->toBe(512)
        ->and($size[1])->toBe(384)
        ->and(file_get_contents($this->storedPhotoPath))->not->toContain("Exif\0\0")
        ->and($reloadedUser->profileImageUrl)->toMatch('/^[a-z0-9-]+-[0-9a-f-]{36}\.jpg$/');
});
