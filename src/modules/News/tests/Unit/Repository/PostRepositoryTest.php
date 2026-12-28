<?php

declare(strict_types=1);

use ClientFence\Mod\News\Entity\Post;
use ClientFence\Mod\News\Repository\PostRepository;
use Doctrine\ORM\QueryBuilder;

test('get search query builder builds all supported filters', function (): void {
    $whereCalls = [];
    $parameters = [];

    $queryBuilder = Mockery::mock(QueryBuilder::class);
    $queryBuilder->shouldReceive('andWhere')->times(4)->andReturnUsing(function (string $clause) use (&$whereCalls, $queryBuilder) {
        $whereCalls[] = $clause;

        return $queryBuilder;
    });
    $queryBuilder->shouldReceive('setParameter')->times(4)->andReturnUsing(function (string $name, mixed $value) use (&$parameters, $queryBuilder) {
        $parameters[$name] = $value;

        return $queryBuilder;
    });
    $queryBuilder->shouldReceive('addSelect')->andReturn($queryBuilder);
    $queryBuilder->shouldReceive('orderBy')->with('p.pinned', 'DESC')->once()->andReturn($queryBuilder);
    $queryBuilder->shouldReceive('addOrderBy')->andReturn($queryBuilder);

    $repository = Mockery::mock(PostRepository::class)->makePartial();
    $repository->shouldReceive('createQueryBuilder')->with('p')->once()->andReturn($queryBuilder);

    $result = $repository->getSearchQueryBuilder([
        'id' => '7',
        'status' => 'active',
        'search' => 'release',
        'section' => 'billing',
    ]);

    expect($result)->toBe($queryBuilder);
    expect($whereCalls)->toBe([
        'p.id = :id',
        'p.status = :status',
        '(p.title LIKE :search OR p.slug LIKE :search OR COALESCE(p.description, \'\') LIKE :search OR COALESCE(p.section, \'\') LIKE :search OR COALESCE(p.content, \'\') LIKE :search)',
        'p.section LIKE :section',
    ]);
    expect($parameters)->toBe([
        'id' => 7,
        'status' => 'active',
        'search' => '%release%',
        'section' => '%billing%',
    ]);
});

describe('visible news sections', function (): void {
    beforeEach(function (): void {
        $config = Doctrine\ORM\ORMSetup::createAttributeMetadataConfig([dirname(__DIR__, 3) . '/Entity'], true);
        $config->setProxyDir(sys_get_temp_dir());
        $config->setProxyNamespace('ClientFence\\Tests\\DoctrineProxies');
        $this->em = new Doctrine\ORM\EntityManager(Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config);
        (new Doctrine\ORM\Tools\SchemaTool($this->em))->createSchema([$this->em->getClassMetadata(Post::class)]);
        $this->repository = $this->em->getRepository(Post::class);
    });

    test('section_exact filters visible posts by the whole trimmed section', function (): void {
        $posts = [
            (new Post('Invoice reminders', 'reminders'))->setSection('Billing news'),
            (new Post('Scheduled invoices', 'invoices'))->setSection(' Billing news '),
            (new Post('Archived invoices', 'archived'))->setSection('Old Billing news'),
            (new Post('Draft invoices', 'draft'))->setSection('Billing news')->setStatus(Post::STATUS_DRAFT),
        ];
        foreach ($posts as $post) {
            $this->em->persist($post);
        }
        $this->em->flush();

        $slugs = fn (string $section): array => array_map(
            static fn (Post $post): string => $post->getSlug(),
            $this->repository->getVisibleQueryBuilder(['section_exact' => $section])->getQuery()->getResult(),
        );

        expect($slugs('Billing news'))->toEqualCanonicalizing(['reminders', 'invoices'])
            ->and($slugs(''))->toEqualCanonicalizing(['reminders', 'invoices', 'archived']);
    });

    test('lists distinct sorted sections from visible posts within the given ids', function (): void {
        $posts = [
            (new Post('Network status', 'network'))->setSection('Network'),
            (new Post('Invoices', 'invoices'))->setSection('Billing'),
            (new Post('Payments', 'payments'))->setSection(' Billing '),
            (new Post('Empty section', 'empty'))->setSection(''),
            (new Post('Blank section', 'blank'))->setSection('   '),
            new Post('No section', 'no-section'),
            (new Post('Draft', 'draft'))->setSection('Draft')->setStatus(Post::STATUS_DRAFT),
            (new Post('Planned', 'planned'))->setSection('Planned')->setPublishAt(new DateTime('+1 day')),
            (new Post('Expired', 'expired'))->setSection('Expired')->setExpiresAt(new DateTime('-1 day')),
        ];
        foreach ([...$posts, (new Post('Other site', 'other-site'))->setSection('Other site')] as $post) {
            $this->em->persist($post);
        }
        $this->em->flush();

        $ids = array_map(static fn (Post $post): int => $post->getId(), $posts);
        expect($this->repository->findVisibleSections($ids))->toBe(['Billing', 'Network']);
    });
});
