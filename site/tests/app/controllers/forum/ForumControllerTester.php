<?php

namespace tests\app\controllers\forum;

use app\controllers\forum\ForumController;
use app\entities\UserEntity;
use app\entities\forum\Post;
use app\entities\forum\Thread;
use app\libraries\Core;
use app\libraries\Output;
use app\libraries\database\AbstractDatabase;
use app\libraries\database\DatabaseQueries;
use app\models\Config;
use app\models\DateTimeFormat;
use app\models\User;
use app\repositories\forum\PostRepository;
use Doctrine\Common\Collections\ArrayCollection;
use tests\BaseUnitTest;

class ForumControllerTester extends BaseUnitTest {
    public function tearDown(): void {
        $_POST = [];
        parent::tearDown();
    }

    private function createControllerWithCapturedStats(array $deleted_post_counts, ?User $submitty_user): array {
        $core = new Core();

        $config = $this->createMockModel(Config::class);
        $config->method('getTimezone')->willReturn(new \DateTimeZone("America/New_York"));
        $core->setConfig($config);

        $queries = $this->createMock(DatabaseQueries::class);
        $queries->method('getPosts')->willReturn([]);
        $queries->method('getUpDucks')->willReturn([]);
        $queries->method('getSubmittyUser')->willReturn($submitty_user);
        $core->setQueries($queries);

        $course_db = new class ($deleted_post_counts) extends AbstractDatabase {
            private array $deleted_post_counts;
            public string $last_query = '';

            public function __construct(array $deleted_post_counts) {
                parent::__construct([]);
                $this->deleted_post_counts = $deleted_post_counts;
            }

            public function getConnectionDetails(): array {
                return [];
            }

            public function fromDatabaseToPHPArray($text, $parse_bools = false, $start = 0, &$end = null): array {
                return [];
            }

            public function fromPHPToDatabaseArray($array): string {
                return '{}';
            }

            public function query($query, $parameters = []): void {
                $this->last_query = $query;
            }

            public function rows(): array {
                return $this->deleted_post_counts;
            }
        };
        $core->setCourseDatabase($course_db);

        $output = new class ($core) extends Output {
            public ?array $rendered_output = null;

            public function renderOutput($view, string $function, ...$args) {
                $this->rendered_output = [
                    'view' => $view,
                    'function' => $function,
                    'args' => $args,
                ];
                return null;
            }
        };
        $core->setOutput($output);

        return [new ForumController($core), $output, $course_db];
    }

    public function testShowStatsIncludesUserWithOnlyDeletedPosts(): void {
        $user = $this->createMockModel(User::class);
        $user->method('getDisplayedGivenName')->willReturn('Deleted');
        $user->method('getDisplayedFamilyName')->willReturn('User');

        [$controller, $output, $course_db] = $this->createControllerWithCapturedStats(
            [
                ['author_user_id' => 'deleted_only', 'num_deleted_posts' => '2'],
            ],
            $user
        );

        $controller->showStats();

        $this->assertNotNull($output->rendered_output);
        $this->assertSame('forum\\ForumThread', $output->rendered_output['view']);
        $this->assertSame('statPage', $output->rendered_output['function']);
        $this->assertStringContainsString('GROUP BY author_user_id', $course_db->last_query);

        $users = $output->rendered_output['args'][0];
        $this->assertCount(1, $users);
        $this->assertArrayHasKey('deleted_only', $users);
        $this->assertSame('Deleted', $users['deleted_only']['given_name']);
        $this->assertSame('User', $users['deleted_only']['family_name']);
        $this->assertSame(2, $users['deleted_only']['num_deleted_posts']);
        $this->assertSame(0, $users['deleted_only']['total_threads']);
        $this->assertSame(0, $users['deleted_only']['total_upducks']);
        $this->assertSame([], $users['deleted_only']['posts']);
        $this->assertSame([], $users['deleted_only']['id']);
        $this->assertSame([], $users['deleted_only']['timestamps']);
        $this->assertSame([], $users['deleted_only']['thread_id']);
        $this->assertSame([], $users['deleted_only']['thread_title']);
    }

    private function createSinglePostController(bool $access_grading, Post $post): array {
        $_POST = ['post_id' => '5', 'reply_level' => '1', 'post_box_id' => '1'];
        $core = $this->createMockCore([], ['access_grading' => $access_grading]);
        $repo = $this->createMock(PostRepository::class);
        $repo->method('getPostDetail')->willReturn($post);
        $core->getCourseEntityManager()->method('getRepository')->willReturn($repo);
        return [new ForumController($core), $core];
    }

    public function testGetSinglePostHidesDeletedPostFromStudents(): void {
        $post = $this->createMock(Post::class);
        $post->method('isDeleted')->willReturn(true);
        $post->expects($this->never())->method('setReplyLevel');
        [$controller, $core] = $this->createSinglePostController(false, $post);

        $controller->getSinglePost();

        $response = json_decode($core->getOutput()->getOutput(), true);
        $this->assertSame('fail', $response['status']);
        $this->assertSame('Invalid post id : 5', $response['message']);
    }

    public function testGetSinglePostShowsDeletedPostToGraders(): void {
        // Stop at the first step after the access check, so the test doesn't need to render the post
        $post = $this->createMock(Post::class);
        $post->method('isDeleted')->willReturn(true);
        $post->expects($this->once())->method('setReplyLevel')->willThrowException(new \RuntimeException('post loaded'));
        [$controller] = $this->createSinglePostController(true, $post);

        $this->expectExceptionMessage('post loaded');
        $controller->getSinglePost();
    }

    public function testGetSinglePostShowsLivePostToStudents(): void {
        $post = $this->createMock(Post::class);
        $post->method('isDeleted')->willReturn(false);
        $post->expects($this->once())->method('setReplyLevel')->willThrowException(new \RuntimeException('post loaded'));
        [$controller] = $this->createSinglePostController(false, $post);

        $this->expectExceptionMessage('post loaded');
        $controller->getSinglePost();
    }

    private function getEditThreadContent(Thread $thread): array {
        $_POST = ['post_id' => '5', 'thread_id' => '7'];
        $core = $this->createMockCore(
            ['course_path' => sys_get_temp_dir()],
            ['access_full_grading' => true],
            [],
            ['forum.modify_post']
        );
        $core->getConfig()->method('getDateTimeFormat')->willReturn(new DateTimeFormat($core, 'MDY'));
        $core->method('buildCourseUrl')->willReturn('http://example.com/display_file');
        $core->getOutput()->loadTwig();

        $thread->method('getId')->willReturn(7);
        $thread->method('getTitle')->willReturn('Thread title');
        $thread->method('getStatus')->willReturn(0);
        $thread->method('getLockDate')->willReturn(null);
        $thread->method('getCategories')->willReturn(new ArrayCollection());

        $author = $this->createMock(UserEntity::class);
        $author->method('getId')->willReturn('instructor');

        $post = $this->createMock(Post::class);
        $post->method('getThread')->willReturn($thread);
        $post->method('getAuthor')->willReturn($author);
        $post->method('getContent')->willReturn('First post');
        $post->method('getTimestamp')->willReturn(new \DateTime('2026-01-01 10:00:00'));
        $post->method('isAnonymous')->willReturn(false);
        $post->method('isRenderMarkdown')->willReturn(false);
        $post->method('getAttachments')->willReturn(new ArrayCollection());

        $repo = $this->createMock(PostRepository::class);
        $repo->method('getPostDetail')->willReturn($post);
        $core->getCourseEntityManager()->method('getRepository')->willReturn($repo);

        (new ForumController($core))->getEditPostContent();

        $response = json_decode($core->getOutput()->getOutput(), true);
        $this->assertSame('success', $response['status']);
        return $response['data'];
    }

    public function testGetEditPostContentOmitsExpirationForUnpinnedThread(): void {
        $thread = $this->createMock(Thread::class);
        $thread->method('isPinned')->willReturn(false);
        $thread->method('getPinnedExpiration')->willReturn(new \DateTime('1900-01-01 00:00:00'));

        $data = $this->getEditThreadContent($thread);

        $this->assertArrayHasKey('expiration', $data);
        $this->assertNull($data['expiration']);
    }

    public function testGetEditPostContentIncludesExpirationForPinnedThread(): void {
        $thread = $this->createMock(Thread::class);
        $thread->method('isPinned')->willReturn(true);
        $thread->method('getPinnedExpiration')->willReturn(new \DateTime('2099-03-04 17:30:00'));

        $data = $this->getEditThreadContent($thread);

        $this->assertSame('3/4/2099 5:30 PM', $data['expiration']);
    }
}
