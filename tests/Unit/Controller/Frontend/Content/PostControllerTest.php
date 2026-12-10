<?php

namespace UserAccessManager\Tests\Unit\Controller\Frontend\Content;

use PHPUnit\Framework\MockObject\MockObject;
use ReflectionException;
use stdClass;
use UserAccessManager\Controller\Frontend\Content\PostController;
use UserAccessManager\Object\ObjectHandler;
use UserAccessManager\Tests\StringMatchIgnoreWhitespace as MatchIgnoreWhitespace;
use UserAccessManager\Tests\Unit\UserAccessManagerTestCase;
use UserAccessManager\UserGroup\UserGroupTypeException;
use WP_Comment;
use WP_Error;
use WP_Post;
use WP_Post_Type;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;
use WP_User;

/**
 * @coversDefaultClass \UserAccessManager\Controller\Frontend\Content\PostController
 */
class PostControllerTest extends UserAccessManagerTestCase
{
    /**
     * @group  unit
     * @covers ::__construct()
     */
    public function testCanCreateInstance()
    {
        $frontendPostController = new PostController(
            $this->getPhp(),
            $this->getWordpress(),
            $this->getWordpressConfig(),
            $this->getMainConfig(),
            $this->getUtil(),
            $this->getObjectHandler(),
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $this->getAccessHandler(),
            $this->getDatabase()
        );

        self::assertInstanceOf(PostController::class, $frontendPostController);
    }

    /**
     * @group  unit
     * @covers ::parseQuery()
     * @covers ::filtersSuppressed()
     * @throws UserGroupTypeException
     */
    public function testParseQuery()
    {
        $accessHandler = $this->getAccessHandler();
        $accessHandler->expects($this->exactly(4))
            ->method('getExcludedPosts')
            ->will($this->onConsecutiveCalls([3, 2, 1], [], [3], [2, 3, 5]));

        $frontendPostController = new PostController(
            $this->getPhp(),
            $this->getWordpress(),
            $this->getWordpressConfig(),
            $this->getMainConfig(),
            $this->getUtil(),
            $this->getObjectHandler(),
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $this->getDatabase()
        );

        /**
         * @var MockObject|WP_Query $wpQuery
         */
        $wpQuery = $this->getMockBuilder('\WP_Query')->getMock();
        $wpQuery->query_vars = [];

        $frontendPostController->parseQuery($wpQuery);
        self::assertEquals($wpQuery, $wpQuery);

        $wpQuery->query_vars['suppress_filters'] = false;
        $frontendPostController->parseQuery($wpQuery);
        self::assertEquals($wpQuery, $wpQuery);

        $wpQuery->query_vars['suppress_filters'] = true;
        $frontendPostController->parseQuery($wpQuery);
        self::assertEquals([3, 2, 1], $wpQuery->query_vars['post__not_in']);

        $wpQuery->query_vars['post__not_in'] = [1, 1, 2, 4];
        $frontendPostController->parseQuery($wpQuery);
        self::assertEquals([1, 1, 2, 4], $wpQuery->query_vars['post__not_in']);

        $frontendPostController->parseQuery($wpQuery);
        self::assertEqualsCanonicalizing([1, 2, 3, 4], $wpQuery->query_vars['post__not_in']);

        $frontendPostController->parseQuery($wpQuery);
        self::assertEqualsCanonicalizing([1, 2, 3, 4, 5], $wpQuery->query_vars['post__not_in']);
    }

    /**
     * @group  unit
     * @covers ::postsPreQuery()
     * @covers ::filtersSuppressed()
     * @covers ::extractOwnFilters()
     * @covers ::getWordpressFilters()
     */
    public function testPostsPreQuery()
    {
        $wordpress = $this->getWordpress();

        $frontendPostControllerMock = $this->createMock(PostController::class);
        $postsFilter = new stdClass();
        $postsFilter->callbacks = [
            5 => [],
            10 => [
                ['function' => [new stdClass(), 'showPosts']],
                ['function' => [$frontendPostControllerMock, 'someFunction']],
                ['function' => [$frontendPostControllerMock, 'showPosts']],
                ['function' => 'someFunction']
            ]
        ];

        $firstFilter = [
            'the_posts' => 'the_posts_content',
            'posts_results' => 'posts_results_content',
            'other_filter' => 'other_filter_content'
        ];
        $secondFilters = [
            'the_posts' => $postsFilter,
            'posts_results' => 'posts_results_content',
            'other_filter' => 'other_filter_content'
        ];

        $wordpress->expects($this->exactly(2))
            ->method('getFilters')
            ->will($this->onConsecutiveCalls($firstFilter, $secondFilters));

        $expectedPostsFilter = new stdClass();
        $expectedPostsFilter->callbacks = [10 => [['function' => [$frontendPostControllerMock, 'showPosts']]]];
        $expectedFilters = [
            'the_posts' => $expectedPostsFilter,
            'other_filter' => 'other_filter_content'
        ];

        $wordpress->expects($this->once())
            ->method('setFilters')
            ->with($expectedFilters);

        $frontendPostController = new PostController(
            $this->getPhp(),
            $wordpress,
            $this->getWordpressConfig(),
            $this->getMainConfig(),
            $this->getUtil(),
            $this->getObjectHandler(),
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $this->getAccessHandler(),
            $this->getDatabase()
        );

        /**
         * @var WP_Query $wpQuery
         */
        $wpQuery = $this->getMockBuilder('\WP_Query')->getMock();

        self::assertEquals(
            ['firstPost', 'secondPost'],
            $frontendPostController->postsPreQuery(['firstPost', 'secondPost'], $wpQuery)
        );

        $wpQuery->query_vars = ['suppress_filters' => false];

        self::assertEquals(['firstPost'], $frontendPostController->postsPreQuery(['firstPost'], $wpQuery));
        self::assertFalse($wpQuery->query_vars['suppress_filters']);

        $wpQuery->query_vars = ['suppress_filters' => true];

        self::assertEquals(['firstPost'], $frontendPostController->postsPreQuery(['firstPost'], $wpQuery));
        self::assertTrue($wpQuery->query_vars['suppress_filters']);
        self::assertEquals([], $frontendPostController->getWordpressFilters());

        $wpQuery->query_vars = ['suppress_filters' => true];
        self::assertEquals(['firstPost'], $frontendPostController->postsPreQuery(['firstPost'], $wpQuery));
        self::assertFalse($wpQuery->query_vars['suppress_filters']);
        self::assertEquals(
            [
                'the_posts' => $expectedPostsFilter,
                'posts_results' => 'posts_results_content'
            ],
            $frontendPostController->getWordpressFilters()
        );
    }

    /**
     * @group  unit
     * @covers ::restoreFilters()
     * @covers ::getWordpressFilters()
     * @throws ReflectionException
     */
    public function testRestoreFilters()
    {
        $wordpress = $this->getWordpress();
        $wordpress->expects($this->once())
            ->method('getFilters')
            ->will($this->returnValue(['firstFilter' => 'firstFilterValue']));

        $wordpress->expects($this->once())
            ->method('setFilters')
            ->with([
                'firstFilter' => 'firstFilterValue',
                'secondFilter' => 'secondFilterValue'
            ]);

        $frontendPostController = new PostController(
            $this->getPhp(),
            $wordpress,
            $this->getWordpressConfig(),
            $this->getMainConfig(),
            $this->getUtil(),
            $this->getObjectHandler(),
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $this->getAccessHandler(),
            $this->getDatabase()
        );

        $this->callMethod($frontendPostController, 'restoreFilters');
        $this->setValue($frontendPostController, 'wordpressFilters', ['secondFilter' => 'secondFilterValue']);
        $this->callMethod($frontendPostController, 'restoreFilters');
        self::assertEquals([], $frontendPostController->getWordpressFilters());
    }

    /**
     * @param int $id
     * @param string $postType
     * @param null $title
     * @param null $content
     * @param bool $closed
     * @param string $postMimeType
     * @return MockObject|WP_Post
     */
    private function getPost(
        int    $id,
        string $postType = 'post',
        $title = null,
        $content = null,
        bool   $closed = false,
        string $postMimeType = 'post/mime/type'
    ): MockObject|WP_Post {
        /**
         * @var MockObject|WP_Post $post
         */
        $post = $this->getMockBuilder('\WP_Post')->getMock();
        $post->ID = $id;
        $post->post_type = $postType;
        $post->post_title = ($title === null) ? "title{$id}" : $title;
        $post->post_content = ($content === null) ?
            "[LOGIN_FORM] content{$id}<!--more-->text<!--more-->\\contentAfter" : $content;
        $post->post_excerpt = "excerpt{$id}";
        $post->comment_status = ($closed === true) ? 'close' : 'open';
        $post->post_mime_type = $postMimeType;

        return $post;
    }

    private function getRestrictedPost(
        int $id,
        string $postType,
        ?string $title,
        string $content,
        bool $closed = false
    ): MockObject|WP_Post {
        $post = $this->getPost($id, $postType, $title, $content, $closed);
        $post->post_excerpt = '';

        return $post;
    }

    /**
     * @group  unit
     * @covers ::showPosts()
     * @covers ::showPages()
     * @covers ::filterRawPosts()
     * @covers ::getPost()
     * @covers ::processPost()
     * @covers ::processPostContent()
     * @throws UserGroupTypeException
     * @throws ReflectionException
     */
    public function testShowPostsAtAdminPanel()
    {
        $wordpress = $this->getWordpress();

        $wordpress->expects($this->exactly(4))
            ->method('isFeed')
            ->will($this->onConsecutiveCalls(true, true, false, false));

        $wordpress->expects($this->once())
            ->method('getFilters');

        $wordpress->expects($this->once())
            ->method('setFilters');

        $wordpressConfig = $this->getWordpressConfig();

        $wordpressConfig->expects($this->exactly(15))
            ->method('atAdminPanel')
            ->will($this->returnValue(true));

        $mainConfig = $this->getMainConfig();

        $mainConfig->expects($this->exactly(2))
            ->method('protectFeed')
            ->will($this->onConsecutiveCalls(false, true));

        $mainConfig->expects($this->exactly(7))
            ->method('hidePostType')
            ->withConsecutive(
                ['post'],
                ['other'],
                ['post'],
                ['other'],
                ['post'],
                ['post'],
                ['other']
            )
            ->will($this->onConsecutiveCalls(
                false,
                true,
                false,
                true,
                false,
                true,
                false
            ));

        $accessHandler = $this->getAccessHandler();

        $accessHandler->expects($this->exactly(11))
            ->method('checkObjectAccess')
            ->withConsecutive(
                ['post', 5],
                ['post', 6],
                ['other', 7],
                ['post', 8],
                ['post', 9],
                ['post', 10],
                ['other', 11],
                ['post', 12],
                ['post', 13],
                ['page', 14],
                ['other', 15]
            )
            ->will($this->onConsecutiveCalls(
                false,
                true,
                false,
                false,
                true,
                true,
                false,
                false,
                false,
                true,
                false
            ));

        $frontendPostController = new PostController(
            $this->getPhp(),
            $wordpress,
            $wordpressConfig,
            $mainConfig,
            $this->getUtil(),
            $this->getObjectHandler(),
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $this->getDatabase()
        );

        $posts = [
            1 => $this->getPost(1),
            2 => $this->getPost(2),
            3 => $this->getPost(3, 'other'),
            4 => $this->getPost(4)
        ];

        $posts2 = [
            5 => $this->getPost(5),
            6 => $this->getPost(6),
            7 => $this->getPost(7, 'other'),
            8 => $this->getPost(8)
        ];

        $posts3 = [
            9 => $this->getPost(9),
            10 => $this->getPost(10),
            11 => $this->getPost(11, 'other'),
            12 => $this->getPost(12)
        ];

        $pages = [
            13 => $this->getPost(13),
            14 => $this->getPost(14, 'page'),
            15 => $this->getPost(15, 'other')
        ];


        self::assertEquals($posts, $frontendPostController->showPosts($posts));
        self::assertEquals([$this->getPost(6)], $frontendPostController->showPosts($posts2));
        self::assertEquals([$this->getPost(9), $this->getPost(10)], $frontendPostController->showPosts($posts3));
        self::setValue($frontendPostController, 'wordpressFilters', ['a' => 'b']);
        self::assertEquals([], $frontendPostController->showPosts());
        self::setValue($frontendPostController, 'wordpressFilters', []);
        self::assertEquals([], $frontendPostController->showPages());
        self::assertEquals([$this->getPost(14, 'page')], $frontendPostController->showPages($pages));
        self::assertEquals([$this->getPost(14, 'page')], $frontendPostController->showPages($pages));
    }

    /**
     * @group  unit
     * @covers ::showPosts()
     * @covers ::showPages()
     * @covers ::getPost()
     * @covers ::processPost()
     * @covers ::processPostContent()
     * @covers ::filterRawPosts()
     * @throws UserGroupTypeException
     */
    public function testShowPosts()
    {
        $wordpress = $this->getWordpress();

        $wordpress->expects($this->once())
            ->method('isFeed')
            ->will($this->returnValue(false));

        $wordpressConfig = $this->getWordpressConfig();

        $wordpressConfig->expects($this->exactly(12))
            ->method('atAdminPanel')
            ->will($this->returnValue(false));

        $mainConfig = $this->getMainConfig();

        $mainConfig->expects($this->exactly(6))
            ->method('hidePostType')
            ->withConsecutive(['post'], ['other'], ['post'], ['page'], ['post'], ['other'])
            ->will($this->onConsecutiveCalls(false, false, true, false, false, false));

        $mainConfig->expects($this->exactly(5))
            ->method('getPostTypeContent')
            ->withConsecutive(['post'], ['other'], ['page'], ['post'], ['other'])
            ->will($this->returnValue('postContent'));

        $mainConfig->expects($this->exactly(5))
            ->method('showPostTypeContentBeforeMore')
            ->withConsecutive(
                ['post'],
                ['other'],
                ['page'],
                ['post'],
                ['other']
            )
            ->will($this->onConsecutiveCalls(
                true,
                false,
                false,
                false,
                false
            ));

        $mainConfig->expects($this->exactly(5))
            ->method('hidePostTypeTitle')
            ->withConsecutive(['post'], ['other'], ['page'], ['post'], ['other'])
            ->will($this->onConsecutiveCalls(true, false, true, false, true));

        $mainConfig->expects($this->exactly(3))
            ->method('getPostTypeTitle')
            ->withConsecutive(['post'], ['page'], ['other'])
            ->will($this->returnValue('postTitle'));

        $mainConfig->expects($this->exactly(5))
            ->method('lockPostTypeComments')
            ->withConsecutive(['post'], ['other'], ['page'], ['post'], ['other'])
            ->will($this->onConsecutiveCalls(false, true, true, false, false));

        $objectHandler = $this->getObjectHandler();

        $objectHandler->expects($this->exactly(4))
            ->method('getPost')
            ->withConsecutive([1], [2], [5], [9])
            ->will($this->returnCallback(function ($postId) {
                if ($postId === 5 || $postId === 9) {
                    return false;
                }

                return $this->getPost($postId);
            }));

        $accessHandler = $this->getAccessHandler();

        $accessHandler->expects($this->exactly(7))
            ->method('checkObjectAccess')
            ->withConsecutive(
                ['post', 1],
                ['post', 2],
                ['other', 3],
                ['post', 4],
                ['page', 6],
                ['post', 7],
                ['other', 8]
            )
            ->will($this->onConsecutiveCalls(true, false, false, false, false, false, false));

        $frontendPostController = new PostController(
            $this->getPhp(),
            $wordpress,
            $wordpressConfig,
            $mainConfig,
            $this->getUtil(),
            $objectHandler,
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $this->getDatabase()
        );

        $stdClassPost = new stdClass();
        $stdClassPost->ID = 2;

        $invalidStdClassPost = new stdClass();

        $posts = [
            1 => 1,
            2 => $stdClassPost,
            3 => $this->getPost(3, 'other'),
            4 => $this->getPost(4),
            5 => 5,
            6 => 'invalid',
            7 => $invalidStdClassPost
        ];

        $pages = [
            6 => $this->getPost(6, 'page'),
            7 => $this->getPost(7),
            8 => $this->getPost(8, 'other'),
            9 => 9
        ];


        self::assertEquals(
            [
                $this->getPost(1),
                $this->getRestrictedPost(2, 'post', 'postTitle', '[LOGIN_FORM] content2 postContent'),
                $this->getRestrictedPost(3, 'other', null, 'postContent', true),
                5,
                'invalid',
                $invalidStdClassPost
            ],
            $frontendPostController->showPosts($posts)
        );
        self::assertEquals(
            [
                $this->getRestrictedPost(6, 'page', 'postTitle', 'postContent', true),
                $this->getRestrictedPost(7, 'post', null, 'postContent'),
                $this->getRestrictedPost(8, 'other', 'postTitle', 'postContent'),
                9
            ],
            $frontendPostController->showPages($pages)
        );
    }

    /**
     * Regression test for plugin conflict where a fresh WP_Post instance
     * (e.g. produced by WordPress core's `_set_preview` swap before `the_posts`
     * runs) was discarded in favor of an earlier cached instance with the same
     * ID, leaking the published content into previews.
     *
     * @group  unit
     * @covers ::showPosts()
     * @covers ::filterRawPosts()
     * @covers ::getProcessedPost()
     * @throws UserGroupTypeException
     */
    public function testShowPostsReprocessesNewInstanceForSameId(): void
    {
        $wordpress = $this->getWordpress();
        $wordpress->method('isFeed')->willReturn(false);

        $wordpressConfig = $this->getWordpressConfig();
        $wordpressConfig->method('atAdminPanel')->willReturn(true);

        $mainConfig = $this->getMainConfig();
        $mainConfig->method('protectFeed')->willReturn(false);

        $accessHandler = $this->getAccessHandler();
        $accessHandler->expects($this->exactly(2))
            ->method('checkObjectAccess')
            ->with('post', 100)
            ->willReturn(true);

        $controller = new PostController(
            $this->getPhp(),
            $wordpress,
            $wordpressConfig,
            $mainConfig,
            $this->getUtil(),
            $this->getObjectHandler(),
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $this->getDatabase()
        );

        $publishedPost = $this->getPost(100, 'post', 'title', 'published content');
        $previewPost = $this->getPost(100, 'post', 'title', 'preview content');

        $firstResult = $controller->showPosts([$publishedPost]);
        self::assertSame($publishedPost, $firstResult[0]);

        $secondResult = $controller->showPosts([$previewPost]);
        self::assertSame($previewPost, $secondResult[0]);
    }

    private function getExcerptController(
        bool $isFeed,
        bool $protectFeed,
        bool $hasAccess,
        int $accessChecks,
        bool $hidePostType = false,
        ?WP_Post $globalPost = null
    ): PostController {
        $wordpress = $this->getWordpress();
        $wordpress->method('isFeed')->willReturn($isFeed);
        $wordpress->method('getPost')->with(null)->willReturn($globalPost);
        $wordpress->method('trimExcerpt')
            ->with('')
            ->willReturnCallback(function (string $text, WP_Post $post) {
                return "trimmed {$post->post_content}|{$post->post_excerpt}";
            });

        $mainConfig = $this->getMainConfig();
        $mainConfig->method('protectFeed')->willReturn($protectFeed);
        $mainConfig->method('hidePostType')->with('post')->willReturn($hidePostType);
        $mainConfig->method('getPostTypeContent')->with('post')->willReturn('restricted');
        $mainConfig->method('showPostTypeContentBeforeMore')->with('post')->willReturn(false);

        $objectHandler = $this->getObjectHandler();
        $objectHandler->method('getPost')->with(3)->willReturn($this->getPost(3));

        $accessHandler = $this->getAccessHandler();
        $accessHandler->expects($this->exactly($accessChecks))
            ->method('checkObjectAccess')
            ->with('post', 3)
            ->willReturn($hasAccess);

        return new PostController(
            $this->getPhp(),
            $wordpress,
            $this->getWordpressConfig(),
            $mainConfig,
            $this->getUtil(),
            $objectHandler,
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $this->getDatabase()
        );
    }

    /**
     * @group  unit
     * @covers ::showExcerpt()
     * @covers ::protectsContent()
     * @throws UserGroupTypeException
     */
    public function testShowExcerptTrimsTheRestrictedContentOfAPostLoadedById()
    {
        self::assertEquals(
            'trimmed restricted|',
            $this->getExcerptController(false, false, false, 1)->showExcerpt('secret excerpt', 3)
        );
    }

    /**
     * @group  unit
     * @covers ::showExcerpt()
     * @covers ::protectsContent()
     * @throws UserGroupTypeException
     */
    public function testShowExcerptRestrictsTheExcerptInAProtectedFeedWithoutChangingThePost()
    {
        $post = $this->getPost(3);
        $post->post_excerpt = 'secret excerpt';

        self::assertEquals(
            'trimmed restricted|',
            $this->getExcerptController(true, true, false, 1, false, $this->getPost(4))
                ->showExcerpt('secret excerpt', $post)
        );
        self::assertEquals($this->getPost(3)->post_content, $post->post_content);
        self::assertEquals('secret excerpt', $post->post_excerpt);
    }

    /**
     * @group  unit
     * @covers ::showExcerpt()
     * @throws UserGroupTypeException
     */
    public function testShowExcerptFallsBackToTheGlobalPost()
    {
        self::assertEquals(
            'trimmed restricted|',
            $this->getExcerptController(false, false, false, 1, false, $this->getPost(3))->showExcerpt('secret')
        );
    }

    /**
     * @group  unit
     * @covers ::showExcerpt()
     * @throws UserGroupTypeException
     */
    public function testShowExcerptKeepsTheExcerptOfAnAlreadyProcessedPost()
    {
        $post = $this->getPost(3);
        $controller = $this->getExcerptController(false, false, false, 1);
        $controller->showPosts([$post]);

        self::assertEquals('excerpt', $controller->showExcerpt('excerpt', $post));
    }

    /**
     * @group  unit
     * @covers ::showExcerpt()
     * @throws UserGroupTypeException
     */
    public function testShowExcerptRestrictsAPostRemovedFromTheList()
    {
        $post = $this->getPost(3);
        $controller = $this->getExcerptController(false, false, false, 2, true);
        $controller->showPosts([$post]);

        self::assertEquals('trimmed restricted|', $controller->showExcerpt('secret excerpt', $post));
    }

    /**
     * @group  unit
     * @covers ::showExcerpt()
     * @covers ::protectsContent()
     * @throws UserGroupTypeException
     */
    public function testShowExcerptKeepsTheExcerptWithAccess()
    {
        self::assertEquals(
            'excerpt',
            $this->getExcerptController(false, false, true, 1)->showExcerpt('excerpt', $this->getPost(3))
        );
    }

    /**
     * @group  unit
     * @covers ::showExcerpt()
     * @covers ::protectsContent()
     * @throws UserGroupTypeException
     */
    public function testShowExcerptKeepsTheExcerptInAnUnprotectedFeed()
    {
        self::assertEquals(
            'excerpt',
            $this->getExcerptController(true, false, false, 0)->showExcerpt('excerpt', $this->getPost(3))
        );
    }

    /**
     * @group  unit
     * @covers ::showExcerpt()
     * @throws UserGroupTypeException
     */
    public function testShowExcerptKeepsTheExcerptWithoutAPost()
    {
        self::assertEquals('excerpt', $this->getExcerptController(false, false, false, 0)->showExcerpt('excerpt'));
    }

    /**
     * @group  unit
     * @covers ::getAttachedFile()
     * @throws UserGroupTypeException
     */
    public function testGetAttachedFile()
    {
        $config = $this->getMainConfig();

        $config->expects($this->exactly(3))
            ->method('lockFile')
            ->will($this->onConsecutiveCalls(false, true, true));

        $accessHandler = $this->getAccessHandler();

        $accessHandler->expects($this->exactly(2))
            ->method('checkObjectAccess')
            ->withConsecutive(
                [ObjectHandler::ATTACHMENT_OBJECT_TYPE, 1],
                [ObjectHandler::ATTACHMENT_OBJECT_TYPE, 2]
            )
            ->will($this->returnCallback(function ($objectType, $id) {
                return ($objectType === ObjectHandler::ATTACHMENT_OBJECT_TYPE && $id === 1);
            }));

        $frontendPostController = new PostController(
            $this->getPhp(),
            $this->getWordpress(),
            $this->getWordpressConfig(),
            $config,
            $this->getUtil(),
            $this->getObjectHandler(),
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $this->getDatabase()
        );

        self::assertEquals('testFile.gif', $frontendPostController->getAttachedFile('testFile.gif', 1));
        self::assertEquals('testFile.gif  ', $frontendPostController->getAttachedFile('testFile.gif  ', 1));
        self::assertEquals('firstFile', $frontendPostController->getAttachedFile('firstFile', 1));
        self::assertFalse($frontendPostController->getAttachedFile('secondFile', 2));
    }

    /**
     * @group  unit
     * @covers ::showPostSql()
     * @covers ::addQueryExcludedPostFilter()
     * @covers ::toIdList()
     * @throws UserGroupTypeException
     */
    public function testShowPostSql()
    {
        $database = $this->getDatabase();

        $database->expects($this->exactly(4))
            ->method('getPostsTable')
            ->will($this->returnValue('postTable'));

        $accessHandler = $this->getAccessHandler();

        $accessHandler->expects($this->exactly(4))
            ->method('getExcludedPosts')
            ->will($this->onConsecutiveCalls(
                [],
                [1 => 1],
                [1 => 1, 3 => 3],
                ['sleep(ord(mid(schema(),1))/100)', 3 => 3]
            ));

        $frontendPostController = new PostController(
            $this->getPhp(),
            $this->getWordpress(),
            $this->getWordpressConfig(),
            $this->getMainConfig(),
            $this->getUtil(),
            $this->getObjectHandler(),
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $database
        );

        self::assertEquals('query', $frontendPostController->showPostSql('query'));
        self::assertEquals('query AND postTable.ID NOT IN (1) ', $frontendPostController->showPostSql('query'));
        self::assertEquals('query AND postTable.ID NOT IN (1, 3) ', $frontendPostController->showPostSql('query'));
        // Second-order SQL injection: a non-numeric stored object_id must be neutralised to an integer.
        self::assertEquals('query AND postTable.ID NOT IN (0, 3) ', $frontendPostController->showPostSql('query'));
    }

    /**
     * @param array $properties
     * @return stdClass
     */
    private function createCounts(array $properties): stdClass
    {
        $counts = new stdClass();

        foreach ($properties as $property => $value) {
            $counts->{$property} = $value;
        }

        return $counts;
    }

    /**
     * @group  unit
     * @covers ::showPostCount()
     * @covers ::getPostCountQuery()
     * @throws UserGroupTypeException
     * @throws ReflectionException
     */
    public function testShowPostCount()
    {
        $wordpress = $this->getWordpress();
        $wordpress->expects($this->exactly(3))
            ->method('isUserLoggedIn')
            ->will($this->onConsecutiveCalls(false, true, true));

        $postTypeObject = $this->createMock(WP_Post_Type::class);
        $postTypeObject->cap = new stdClass();
        $postTypeObject->cap->read_private_posts = 'readPrivatePostsValue';

        $wordpress->expects($this->exactly(2))
            ->method('getPostTypeObject')
            ->will($this->returnValue($postTypeObject));

        $wordpress->expects($this->exactly(2))
            ->method('currentUserCan')
            ->with('readPrivatePostsValue')
            ->will($this->onConsecutiveCalls(true, false));

        /**
         * @var MockObject|WP_User $user
         */
        $user = $this->getMockBuilder('\WP_User')->getMock();
        $user->ID = 1;

        $wordpress->expects($this->once())
            ->method('getCurrentUser')
            ->will($this->returnValue($user));

        $database = $this->getDatabase();

        $database->expects($this->exactly(4))
            ->method('getPostsTable')
            ->will($this->returnValue('postTable'));

        $database->expects($this->exactly(4))
            ->method('getResults')
            ->with('preparedQuery', ARRAY_A)
            ->will($this->returnValue([
                ['post_status' => 'firstStatus', 'num_posts' => 3],
                ['post_status' => 'thirdStatus', 'num_posts' => 5],
                ['post_status' => 'invalid', 'num_posts' => 5],
            ]));

        $database->expects($this->exactly(5))
            ->method('prepare')
            ->withConsecutive(
                [
                    new MatchIgnoreWhitespace(
                        'SELECT `post_status`, COUNT(*) AS `num_posts`
                        FROM `postTable`
                        WHERE `post_type` = %s AND `ID` NOT IN (1) GROUP BY `post_status`'
                    ),
                    'type'
                ],
                [
                    new MatchIgnoreWhitespace(
                        'SELECT `post_status`, COUNT(*) AS `num_posts`
                        FROM `postTable`
                        WHERE `post_type` = %s AND `ID` NOT IN (1, 3) GROUP BY `post_status`'
                    ),
                    'type'
                ],
                [
                    new MatchIgnoreWhitespace(
                        'SELECT `post_status`, COUNT(*) AS `num_posts`
                        FROM `postTable`
                        WHERE `post_type` = %s AND `ID` NOT IN (1, 3) GROUP BY `post_status`'
                    ),
                    'type'
                ],
                [
                    new MatchIgnoreWhitespace(
                        'AND (`post_status` != \'private\' OR (`post_author` = %d AND `post_status` = \'private\'))'
                    ),
                    1
                ],
                [
                    new MatchIgnoreWhitespace(
                        'SELECT `post_status`, COUNT(*) AS `num_posts` 
                        FROM `postTable` 
                        WHERE `post_type` = %s 
                          AND `ID` NOT IN (1, 3)
                          AND (`post_status` != \'private\' OR (`post_author` = 1 AND `post_status` = \'private\'))
                        GROUP BY `post_status`'
                    ),
                    'type'
                ]
            )
            ->will($this->onConsecutiveCalls(
                'preparedQuery',
                'preparedQuery',
                'preparedQuery',
                ' AND (`post_status` != \'private\' OR (`post_author` = 1 AND `post_status` = \'private\')) ',
                'preparedQuery'
            ));

        $accessHandler = $this->getAccessHandler();

        $accessHandler->expects($this->exactly(5))
            ->method('getExcludedPosts')
            ->will($this->onConsecutiveCalls(
                [],
                [1 => 1],
                [1 => 1, 3 => 3],
                [1 => 1, 3 => 3],
                [1 => 1, 3 => 3]
            ));

        $frontendPostController = new PostController(
            $this->getPhp(),
            $wordpress,
            $this->getWordpressConfig(),
            $this->getMainConfig(),
            $this->getUtil(),
            $this->getObjectHandler(),
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $database
        );

        $cachedResult = new stdClass();
        $cachedResult->test = 'cachedResult';
        self::setValue($frontendPostController, 'cachedCounts', ['type' => $cachedResult]);
        self::assertEquals(
            $cachedResult,
            $frontendPostController->showPostCount(
                $this->createCounts(['firstStatus' => 3, 'secondStatus' => 8]),
                'type',
                'perm'
            )
        );

        self::setValue($frontendPostController, 'cachedCounts', []);
        self::assertEquals(
            $this->createCounts(['firstStatus' => 3, 'secondStatus' => 8]),
            $frontendPostController->showPostCount(
                $this->createCounts(['firstStatus' => 3, 'secondStatus' => 8]),
                'type',
                'perm'
            )
        );

        self::setValue($frontendPostController, 'cachedCounts', []);
        self::assertEquals(
            $this->createCounts(['firstStatus' => 3, 'secondStatus' => 8]),
            $frontendPostController->showPostCount(
                $this->createCounts(['firstStatus' => 2, 'secondStatus' => 8]),
                'type',
                'perm'
            )
        );

        self::setValue($frontendPostController, 'cachedCounts', []);
        self::assertEquals(
            $this->createCounts(['firstStatus' => 3, 'secondStatus' => 8]),
            $frontendPostController->showPostCount(
                $this->createCounts(['firstStatus' => 2, 'secondStatus' => 8]),
                'type',
                'readable'
            )
        );

        self::setValue($frontendPostController, 'cachedCounts', []);
        self::assertEquals(
            $this->createCounts(['firstStatus' => 3, 'secondStatus' => 8]),
            $frontendPostController->showPostCount(
                $this->createCounts(['firstStatus' => 2, 'secondStatus' => 8]),
                'type',
                'readable'
            )
        );

        self::setValue($frontendPostController, 'cachedCounts', []);
        self::assertEquals(
            $this->createCounts(['firstStatus' => 3, 'secondStatus' => 8]),
            $frontendPostController->showPostCount(
                $this->createCounts(['firstStatus' => 2, 'secondStatus' => 8]),
                'type',
                'readable'
            )
        );
    }

    /**
     * @group  unit
     * @covers ::showPostCount()
     * @covers ::getPostCountQuery()
     * @throws UserGroupTypeException
     */
    public function testShowPostCountCastsExcludedPostsToInt()
    {
        $database = $this->getDatabase();
        $database->expects($this->once())
            ->method('getPostsTable')
            ->will($this->returnValue('postTable'));
        $database->expects($this->once())
            ->method('prepare')
            ->with(
                new MatchIgnoreWhitespace(
                    'SELECT `post_status`, COUNT(*) AS `num_posts`
                    FROM `postTable`
                    WHERE `post_type` = %s AND `ID` NOT IN (1, 2) GROUP BY `post_status`'
                ),
                'type'
            )
            ->will($this->returnValue('preparedQuery'));
        $database->expects($this->once())
            ->method('getResults')
            ->with('preparedQuery', ARRAY_A)
            ->will($this->returnValue([['post_status' => 'firstStatus', 'num_posts' => 7]]));

        $accessHandler = $this->getAccessHandler();
        $accessHandler->expects($this->once())
            ->method('getExcludedPosts')
            ->will($this->returnValue([1 => 1, 2 => '2ignored']));

        $frontendPostController = new PostController(
            $this->getPhp(),
            $this->getWordpress(),
            $this->getWordpressConfig(),
            $this->getMainConfig(),
            $this->getUtil(),
            $this->getObjectHandler(),
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $database
        );

        self::assertEquals(
            7,
            $frontendPostController->showPostCount($this->createCounts(['firstStatus' => 0]), 'type', 'perm')
                ->firstStatus
        );
    }

    /**
     * @param int $postId
     * @param null $content
     * @return MockObject|WP_Comment
     */
    private function getComment(int $postId, $content = null): MockObject|WP_Comment
    {
        /**
         * @var MockObject|WP_Comment $comment
         */
        $comment = $this->getMockBuilder('\WP_Comment')->getMock();
        $comment->comment_post_ID = $postId;
        $comment->comment_content = ($content === null) ? "commentContent$postId" : $content;

        return $comment;
    }

    /**
     * @group  unit
     * @covers ::showComment()
     * @covers ::hidePostComment()
     * @throws UserGroupTypeException
     */
    public function testShowComment()
    {
        $wordpressConfig = $this->getWordpressConfig();

        $wordpressConfig->expects($this->exactly(3))
            ->method('atAdminPanel')
            ->will($this->onConsecutiveCalls(true, false, false));

        $mainConfig = $this->getMainConfig();

        $mainConfig->expects($this->exactly(5))
            ->method('lockPostTypeComments')
            ->withConsecutive(['post'], ['page'], ['post'], ['post'], ['post'])
            ->will($this->onConsecutiveCalls(true, false, false, false, false));

        $mainConfig->expects($this->exactly(4))
            ->method('hidePostType')
            ->withConsecutive(['page'], ['post'], ['post'], ['post'])
            ->will($this->onConsecutiveCalls(true, false, false, false));

        $mainConfig->expects($this->exactly(2))
            ->method('hidePostTypeComments')
            ->withConsecutive(['post'], ['post'])
            ->will($this->onConsecutiveCalls(true, false));

        $mainConfig->expects($this->once())
            ->method('getPostTypeCommentContent')
            ->with('post')
            ->will($this->returnValue('PostTypeCommentContent'));

        $objectHandler = $this->getObjectHandler();

        $objectHandler->expects($this->exactly(7))
            ->method('getPost')
            ->will($this->returnCallback(function ($postId) {
                $type = ($postId === 4) ? 'page' : 'post';
                return ($postId !== 2) ? $this->getPost($postId, $type) : false;
            }));

        $accessHandler = $this->getAccessHandler();

        $accessHandler->expects($this->exactly(6))
            ->method('checkObjectAccess')
            ->withConsecutive(
                ['post', 1],
                ['post', 3],
                ['page', 4],
                ['post', 5],
                ['post', 6],
                ['post', 7]
            )
            ->will($this->onConsecutiveCalls(
                true,
                false,
                false,
                false,
                false,
                false
            ));

        $frontendPostController = new PostController(
            $this->getPhp(),
            $this->getWordpress(),
            $wordpressConfig,
            $mainConfig,
            $this->getUtil(),
            $objectHandler,
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $this->getDatabase()
        );

        $comments = [
            $this->getComment(1),
            $this->getComment(2),
            $this->getComment(3),
            $this->getComment(4),
            $this->getComment(5),
            $this->getComment(6),
            $this->getComment(7)
        ];

        self::assertEquals(
            [
                $this->getComment(1),
                $this->getComment(2),
                $this->getComment(6, 'PostTypeCommentContent'),
                $this->getComment(7)
            ],
            $frontendPostController->showComment($comments)
        );
    }

    /**
     * @group  unit
     * @covers ::showNextPreviousPost()
     * @covers ::addQueryExcludedPostFilter()
     * @throws UserGroupTypeException
     */
    public function testShowNextPreviousPost()
    {
        $accessHandler = $this->getAccessHandler();
        $accessHandler->expects($this->exactly(3))
            ->method('getExcludedPosts')
            ->will($this->onConsecutiveCalls(
                [],
                [2],
                [2, 3, 5]
            ));

        $frontendPostController = new PostController(
            $this->getPhp(),
            $this->getWordpress(),
            $this->getWordpressConfig(),
            $this->getMainConfig(),
            $this->getUtil(),
            $this->getObjectHandler(),
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $this->getDatabase()
        );

        self::assertEquals('query', $frontendPostController->showNextPreviousPost('query'));
        self::assertEquals('query AND p.ID NOT IN (2) ', $frontendPostController->showNextPreviousPost('query'));
        self::assertEquals('query AND p.ID NOT IN (2, 3, 5) ', $frontendPostController->showNextPreviousPost('query'));
    }

    /**
     * @group  unit
     * @covers ::showEditLink()
     * @covers ::getAssignedGroupsHint()
     * @throws UserGroupTypeException
     */
    public function testShowEditLink()
    {
        $mainConfig = $this->getMainConfig();
        $mainConfig->expects($this->exactly(4))
            ->method('showAssignedGroups')
            ->will($this->onConsecutiveCalls(false, true, true, true));

        $mainConfig->expects($this->exactly(4))
            ->method('hideEditLinkOnNoAccess')
            ->will($this->onConsecutiveCalls(false, true, true, true));

        $userGroupHandler = $this->getUserGroupHandler();

        $userGroupHandler->expects($this->exactly(3))
            ->method('getFilteredUserGroupsForObject')
            ->with(ObjectHandler::GENERAL_POST_OBJECT_TYPE, 1)
            ->will($this->onConsecutiveCalls(
                [],
                [
                    $this->getUserGroup(2)
                ],
                [
                    $this->getUserGroup(1, true, false, [''], 'none', 'none', [], [], '<a>test</a>'),
                    $this->getUserGroup(2)
                ]
            ));

        $accessHandler = $this->getAccessHandler();
        $accessHandler->expects($this->exactly(3))
            ->method('checkObjectAccess')
            ->withConsecutive(
                [ObjectHandler::GENERAL_POST_OBJECT_TYPE, 1, true],
                [ObjectHandler::GENERAL_POST_OBJECT_TYPE, 1, true],
                [ObjectHandler::GENERAL_POST_OBJECT_TYPE, 1, true]
            )
            ->will($this->onConsecutiveCalls(true, true, false));

        $frontendPostController = new PostController(
            $this->getPhp(),
            $this->getWordpress(),
            $this->getWordpressConfig(),
            $mainConfig,
            $this->getUtil(),
            $this->getObjectHandler(),
            $this->getUserHandler(),
            $userGroupHandler,
            $accessHandler,
            $this->getDatabase()
        );

        self::assertEquals('link', $frontendPostController->showEditLink('link', 1));
        self::assertEquals('link', $frontendPostController->showEditLink('link', 1));
        self::assertEquals(
            'link | ' . TXT_UAM_ASSIGNED_GROUPS . ': name2',
            $frontendPostController->showEditLink('link', 1)
        );
        self::assertEquals(
            ' ' . TXT_UAM_ASSIGNED_GROUPS . ': &lt;a&gt;test&lt;/a&gt;, name2',
            $frontendPostController->showEditLink('link', 1)
        );
    }

    /**
     * @param array $data
     * @return WP_REST_Response
     */
    private function getRestResponse(array $data): WP_REST_Response
    {
        return new WP_REST_Response($data);
    }

    private function getRestRequest(?int $id, string $method = 'GET', string $route = ''): WP_REST_Request
    {
        $request = new WP_REST_Request($method, $route);

        if ($id !== null) {
            $request->set_url_params(['id' => $id]);
        }

        return $request;
    }

    /**
     * @group  unit
     * @covers ::restrictRestResponse()
     * @throws UserGroupTypeException
     */
    public function testRestrictRestResponseIgnoresUnrelatedResponses()
    {
        $accessHandler = $this->getAccessHandler();
        $accessHandler->expects($this->once())
            ->method('checkObjectAccess')
            ->with('post', 1)
            ->will($this->returnValue(true));

        $frontendPostController = new PostController(
            $this->getPhp(),
            $this->getWordpress(),
            $this->getWordpressConfig(),
            $this->getMainConfig(),
            $this->getUtil(),
            $this->getObjectHandler(),
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $this->getDatabase()
        );

        $response = $this->getRestResponse([]);

        self::assertNull($frontendPostController->restrictRestResponse(null, $this->getPost(1)));
        self::assertSame($response, $frontendPostController->restrictRestResponse($response, null));
        self::assertSame($response, $frontendPostController->restrictRestResponse($response, $this->getPost(1)));
    }

    /**
     * @group  unit
     * @covers ::restrictRestRequest()
     * @covers ::hasRestRouteAccess()
     * @covers ::isEditingRestRoute()
     * @covers ::getRestRouteTarget()
     * @covers ::isReadingRestRequest()
     * @covers ::getRestBaseToPostTypeMap()
     * @covers ::getRestAccessDeniedError()
     * @throws UserGroupTypeException
     */
    public function testRestrictRestRequestDeniesHiddenSingleObjectReads()
    {
        $error = new WP_Error();

        $postTypeObject = $this->createMock(WP_Post_Type::class);
        $postTypeObject->rest_base = 'posts';

        $wordpress = $this->getWordpress();
        $wordpress->expects($this->exactly(3))
            ->method('setRestRequestContext')
            ->with(false);
        $wordpress->expects($this->once())
            ->method('getPostTypeObject')
            ->with('post')
            ->will($this->returnValue($postTypeObject));
        $wordpress->expects($this->once())
            ->method('isUserLoggedIn')
            ->will($this->returnValue(false));
        $wordpress->expects($this->once())
            ->method('getWpError')
            ->with('uam_rest_access_denied', TXT_UAM_REST_ACCESS_DENIED, ['status' => 401])
            ->will($this->returnValue($error));

        $objectHandler = $this->getObjectHandler();
        $objectHandler->expects($this->once())
            ->method('getPostTypes')
            ->will($this->returnValue(['post' => 'post']));

        $wordpressConfig = $this->getWordpressConfig();
        $wordpressConfig->expects($this->any())
            ->method('atAdminPanel')
            ->will($this->returnValue(false));

        $mainConfig = $this->getMainConfig();
        $mainConfig->expects($this->exactly(3))
            ->method('hidePostType')
            ->with('post')
            ->will($this->onConsecutiveCalls(true, true, false));

        $accessHandler = $this->getAccessHandler();
        $accessHandler->expects($this->exactly(2))
            ->method('checkObjectAccess')
            ->with('post', 2)
            ->will($this->onConsecutiveCalls(false, true));

        $frontendPostController = new PostController(
            $this->getPhp(),
            $wordpress,
            $wordpressConfig,
            $mainConfig,
            $this->getUtil(),
            $objectHandler,
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $this->getDatabase()
        );

        $readingRequest = $this->getRestRequest(2, 'GET', '/wp/v2/posts/2');

        // hidden, no access
        self::assertSame($error, $frontendPostController->restrictRestRequest(null, null, $readingRequest));

        // hidden, access granted
        self::assertNull($frontendPostController->restrictRestRequest(null, null, $readingRequest));

        // not hidden
        self::assertNull($frontendPostController->restrictRestRequest(null, null, $readingRequest));
    }

    /**
     * @group  unit
     * @covers ::restrictRestResponse()
     * @covers ::setRestField()
     * @covers ::processPostContent()
     * @throws UserGroupTypeException
     */
    public function testRestrictRestResponseRestrictsContent()
    {
        $wordpressConfig = $this->getWordpressConfig();

        $mainConfig = $this->getMainConfig();
        $mainConfig->expects($this->once())
            ->method('getPostTypeContent')
            ->with('post')
            ->will($this->returnValue('restricted'));
        $mainConfig->expects($this->once())
            ->method('showPostTypeContentBeforeMore')
            ->with('post')
            ->will($this->returnValue(false));
        $mainConfig->expects($this->once())
            ->method('hidePostTypeTitle')
            ->with('post')
            ->will($this->returnValue(true));
        $mainConfig->expects($this->once())
            ->method('getPostTypeTitle')
            ->with('post')
            ->will($this->returnValue('restrictedTitle'));

        $accessHandler = $this->getAccessHandler();
        $accessHandler->expects($this->once())
            ->method('checkObjectAccess')
            ->with('post', 3)
            ->will($this->returnValue(false));

        $frontendPostController = new PostController(
            $this->getPhp(),
            $this->getWordpress(),
            $wordpressConfig,
            $mainConfig,
            $this->getUtil(),
            $this->getObjectHandler(),
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $this->getDatabase()
        );

        $response = $this->getRestResponse([
            'title' => ['rendered' => 'secret title'],
            'content' => ['rendered' => 'secret content', 'protected' => true],
            'excerpt' => ['rendered' => 'secret excerpt'],
            'other' => 'unchanged'
        ]);

        // Single-item request (id matches) but the post type is not hidden, so the
        // content must be stripped rather than fully denied.
        self::assertSame(
            $response,
            $frontendPostController->restrictRestResponse($response, $this->getPost(3), $this->getRestRequest(3))
        );

        self::assertEquals(
            [
                'title' => ['rendered' => 'restrictedTitle'],
                'content' => ['rendered' => 'restricted', 'protected' => false],
                'excerpt' => ['rendered' => 'restricted'],
                'other' => 'unchanged'
            ],
            $response->get_data()
        );
    }

    /**
     * @group  unit
     * @covers ::excludeRestrictedPostsFromRestQuery()
     * @covers ::addExcludedPosts()
     * @throws UserGroupTypeException
     */
    public function testExcludeRestrictedPostsFromRestQuery()
    {
        $accessHandler = $this->getAccessHandler();
        $accessHandler->expects($this->exactly(3))
            ->method('getExcludedPosts')
            ->will($this->onConsecutiveCalls([], [3, 5], [3, 5]));

        $frontendPostController = new PostController(
            $this->getPhp(),
            $this->getWordpress(),
            $this->getWordpressConfig(),
            $this->getMainConfig(),
            $this->getUtil(),
            $this->getObjectHandler(),
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $this->getDatabase()
        );

        self::assertEquals(
            ['post_type' => 'post'],
            $frontendPostController->excludeRestrictedPostsFromRestQuery(['post_type' => 'post'])
        );
        self::assertEqualsCanonicalizing(
            [3, 5],
            $frontendPostController->excludeRestrictedPostsFromRestQuery([])['post__not_in']
        );
        self::assertEquals(
            ['post_type' => 'post', 'post__not_in' => [5, 7, 3]],
            $frontendPostController->excludeRestrictedPostsFromRestQuery(
                ['post_type' => 'post', 'post__not_in' => [5, 7]]
            )
        );
    }

    /**
     * @group  unit
     * @covers ::restrictRestResponse()
     * @covers ::setRestField()
     * @throws UserGroupTypeException
     */
    public function testRestrictRestResponseHandlesPlainAndMissingRestFields()
    {
        $mainConfig = $this->getMainConfig();
        $mainConfig->expects($this->once())
            ->method('getPostTypeContent')
            ->with('post')
            ->will($this->returnValue('restricted'));
        $mainConfig->expects($this->once())
            ->method('showPostTypeContentBeforeMore')
            ->with('post')
            ->will($this->returnValue(false));
        $mainConfig->expects($this->once())
            ->method('hidePostTypeTitle')
            ->with('post')
            ->will($this->returnValue(false));

        $wordpressConfig = $this->getWordpressConfig();

        $accessHandler = $this->getAccessHandler();
        $accessHandler->expects($this->once())
            ->method('checkObjectAccess')
            ->with('post', 1)
            ->will($this->returnValue(false));

        $frontendPostController = new PostController(
            $this->getPhp(),
            $this->getWordpress(),
            $wordpressConfig,
            $mainConfig,
            $this->getUtil(),
            $this->getObjectHandler(),
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $this->getDatabase()
        );

        $response = $this->getRestResponse(['content' => 'secret', 'other' => 'unchanged']);

        self::assertSame(
            $response,
            $frontendPostController->restrictRestResponse($response, $this->getPost(1), $this->getRestRequest(null))
        );
        self::assertEquals(
            ['content' => 'restricted', 'other' => 'unchanged'],
            $response->get_data()
        );
    }

    /**
     * @group  unit
     * @covers ::restrictRestRequest()
     * @covers ::hasRestRouteAccess()
     * @covers ::isEditingRestRoute()
     * @covers ::getRestRouteTarget()
     * @covers ::isReadingRestRequest()
     * @covers ::getRestBaseToPostTypeMap()
     * @throws UserGroupTypeException
     */
    public function testRestrictRestRequestIgnoresNonWritingAndUnknownRequests()
    {
        $postTypeObject = $this->createMock(WP_Post_Type::class);
        $postTypeObject->rest_base = 'posts';

        $wordpress = $this->getWordpress();
        $wordpress->expects($this->exactly(6))
            ->method('setRestRequestContext')
            ->withConsecutive([true], [false], [false], [false], [false], [true]);
        $wordpress->expects($this->once())
            ->method('getPostTypeObject')
            ->with('post')
            ->will($this->returnValue($postTypeObject));

        $objectHandler = $this->getObjectHandler();
        $objectHandler->expects($this->once())
            ->method('getPostTypes')
            ->will($this->returnValue(['post' => 'post']));

        $accessHandler = $this->getAccessHandler();
        $accessHandler->expects($this->never())
            ->method('checkObjectAccess');

        $frontendPostController = new PostController(
            $this->getPhp(),
            $wordpress,
            $this->getWordpressConfig(),
            $this->getMainConfig(),
            $this->getUtil(),
            $objectHandler,
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $this->getDatabase()
        );

        $resultOfAnotherFilter = $this->getRestResponse([]);
        $writingRequest = $this->getRestRequest(2, 'PUT', '/wp/v2/posts/2');
        self::assertSame(
            $resultOfAnotherFilter,
            $frontendPostController->restrictRestRequest($resultOfAnotherFilter, null, $writingRequest)
        );

        self::assertNull($frontendPostController->restrictRestRequest(null, null, null));

        $readingRequest = $this->getRestRequest(2, 'GET', '/wp/v2/posts/2');
        self::assertNull($frontendPostController->restrictRestRequest(null, null, $readingRequest));

        $lowerCaseReadingRequest = $this->getRestRequest(2, 'get', '/wp/v2/posts/2');
        self::assertNull($frontendPostController->restrictRestRequest(null, null, $lowerCaseReadingRequest));

        $collectionRequest = $this->getRestRequest(null, 'POST', '/wp/v2/posts');
        self::assertNull($frontendPostController->restrictRestRequest(null, null, $collectionRequest));

        $unknownRestBaseRequest = $this->getRestRequest(2, 'PUT', '/wp/v2/users/2');
        self::assertNull($frontendPostController->restrictRestRequest(null, null, $unknownRestBaseRequest));

        $editContextCollectionRequest = $this->getRestRequest(null, 'GET', '/wp/v2/posts');
        $editContextCollectionRequest->set_param('context', 'edit');
        self::assertNull($frontendPostController->restrictRestRequest(null, null, $editContextCollectionRequest));
    }

    /**
     * @group  unit
     * @covers ::restrictRestRequest()
     * @covers ::hasRestRouteAccess()
     * @covers ::isEditingRestRoute()
     * @covers ::getRestRouteTarget()
     * @covers ::isReadingRestRequest()
     * @covers ::getRestBaseToPostTypeMap()
     * @covers ::getRestAccessDeniedError()
     * @throws UserGroupTypeException
     */
    public function testRestrictRestRequestDeniesWritingRequestsWithoutAccess()
    {
        $error = new WP_Error();

        $postTypeObject = $this->createMock(WP_Post_Type::class);
        $postTypeObject->rest_base = 'posts';

        $wordpress = $this->getWordpress();
        $wordpress->expects($this->exactly(3))
            ->method('setRestRequestContext')
            ->with(true);
        $wordpress->expects($this->exactly(2))
            ->method('getPostTypeObject')
            ->will($this->onConsecutiveCalls($postTypeObject, null));
        $wordpress->expects($this->once())
            ->method('isUserLoggedIn')
            ->will($this->returnValue(true));
        $wordpress->expects($this->once())
            ->method('getWpError')
            ->with('uam_rest_access_denied', TXT_UAM_REST_ACCESS_DENIED, ['status' => 403])
            ->will($this->returnValue($error));

        $objectHandler = $this->getObjectHandler();
        $objectHandler->expects($this->once())
            ->method('getPostTypes')
            ->will($this->returnValue(['post' => 'post', 'page' => 'page']));

        $accessHandler = $this->getAccessHandler();
        $accessHandler->expects($this->exactly(3))
            ->method('checkObjectAccess')
            ->withConsecutive(['post', 2, true], ['post', 4, true], ['page', 3, true])
            ->will($this->onConsecutiveCalls(false, true, true));

        $frontendPostController = new PostController(
            $this->getPhp(),
            $wordpress,
            $this->getWordpressConfig(),
            $this->getMainConfig(),
            $this->getUtil(),
            $objectHandler,
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $this->getDatabase()
        );

        $writingRequest = $this->getRestRequest(2, 'PUT', '/wp/v2/posts/2');
        self::assertSame($error, $frontendPostController->restrictRestRequest(null, null, $writingRequest));

        $revisionReadingRequest = $this->getRestRequest(4, 'GET', '/wp/v2/posts/4/revisions');
        self::assertNull($frontendPostController->restrictRestRequest(null, null, $revisionReadingRequest));

        $postTypeWithoutRestBaseRequest = $this->getRestRequest(3, 'DELETE', '/wp/v2/page/3');
        self::assertNull($frontendPostController->restrictRestRequest(null, null, $postTypeWithoutRestBaseRequest));
    }

    /**
     * @group  unit
     * @covers ::restrictRestResponse()
     * @throws UserGroupTypeException
     */
    public function testRestrictRestResponseNeverReturnsAnError()
    {
        $mainConfig = $this->getMainConfig();
        $mainConfig->expects($this->exactly(4))
            ->method('getPostTypeContent')
            ->with('post')
            ->will($this->returnValue('restricted'));
        $mainConfig->expects($this->exactly(4))
            ->method('showPostTypeContentBeforeMore')
            ->with('post')
            ->will($this->returnValue(false));
        $mainConfig->expects($this->exactly(4))
            ->method('hidePostTypeTitle')
            ->with('post')
            ->will($this->returnValue(false));
        $mainConfig->expects($this->any())
            ->method('hidePostType')
            ->with('post')
            ->will($this->returnValue(true));

        $wordpressConfig = $this->getWordpressConfig();
        $wordpressConfig->expects($this->any())
            ->method('atAdminPanel')
            ->will($this->returnValue(true));

        $accessHandler = $this->getAccessHandler();
        $accessHandler->expects($this->exactly(4))
            ->method('checkObjectAccess')
            ->with('post', 2)
            ->will($this->returnValue(false));

        $frontendPostController = new PostController(
            $this->getPhp(),
            $this->getWordpress(),
            $wordpressConfig,
            $mainConfig,
            $this->getUtil(),
            $this->getObjectHandler(),
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $this->getDatabase()
        );

        $post = $this->getPost(2);
        $requests = [$this->getRestRequest(2), $this->getRestRequest(999), $this->getRestRequest(null), null];

        foreach ($requests as $request) {
            $response = $this->getRestResponse(['content' => ['rendered' => 'secret']]);
            $result = $frontendPostController->restrictRestResponse($response, $post, $request);

            self::assertSame($response, $result);
            self::assertEquals(['content' => ['rendered' => 'restricted']], $result->get_data());
        }
    }
}
