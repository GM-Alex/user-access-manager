<?php

namespace UserAccessManager\Tests\Unit\Object;

use Exception;
use stdClass;
use UserAccessManager\Object\ObjectHandler;
use UserAccessManager\ObjectMembership\Exception\MissingObjectMembershipHandlerException;
use UserAccessManager\ObjectMembership\ObjectMembershipHandler;
use UserAccessManager\ObjectMembership\Type\PostMembershipHandler;
use UserAccessManager\ObjectMembership\Type\RoleMembershipHandler;
use UserAccessManager\ObjectMembership\Type\TermMembershipHandler;
use UserAccessManager\ObjectMembership\Type\UserMembershipHandler;
use UserAccessManager\Tests\Unit\UserAccessManagerTestCase;
use WP_Post_Type;

/**
 * @coversDefaultClass \UserAccessManager\Object\ObjectHandler
 */
class ObjectHandlerTest extends UserAccessManagerTestCase
{
    /**
     * @group  unit
     * @covers ::__construct()
     */
    public function testCanCreateInstance()
    {
        $objectHandler = new ObjectHandler(
            $this->getPhp(),
            $this->getWordpress(),
            $this->getObjectMembershipHandlerFactory()
        );

        self::assertInstanceOf(ObjectHandler::class, $objectHandler);
    }

    /**
     * @group  unit
     * @covers ::getPostTypes()
     * @return ObjectHandler
     */
    public function testGetPostTypes(): ObjectHandler
    {
        $return = ['a' => 'a1', 'b' => 'b1'];

        $wordpress = $this->getWordpress();

        $wordpress->expects($this->once())
            ->method('getPostTypes')
            ->with(['public' => true])
            ->will($this->returnValue($return));

        $objectHandler = new ObjectHandler(
            $this->getPhp(),
            $wordpress,
            $this->getObjectMembershipHandlerFactory()
        );
        self::assertEquals($return, $objectHandler->getPostTypes());
        self::assertEquals($return, $objectHandler->getPostTypes());

        return $objectHandler;
    }

    /**
     * @group  unit
     * @covers ::getTaxonomies()
     * @return ObjectHandler
     */
    public function testGetTaxonomies(): ObjectHandler
    {
        $return = ['a' => 'a1', 'b' => 'b1'];

        $wordpress = $this->getWordpress();

        $wordpress->expects($this->once())
            ->method('getTaxonomies')
            ->will($this->returnValue($return));

        $objectHandler = new ObjectHandler(
            $this->getPhp(),
            $wordpress,
            $this->getObjectMembershipHandlerFactory()
        );
        self::assertEquals($return, $objectHandler->getTaxonomies());
        self::assertEquals($return, $objectHandler->getTaxonomies());

        return $objectHandler;
    }

    /**
     * @group  unit
     * @covers ::getUser()
     */
    public function testGetUser()
    {
        /**
         * @var stdClass $user
         */
        $user = $this->getMockBuilder('\WP_User')->getMock();
        $user->id = 1;

        $wordpress = $this->getWordpress();

        $wordpress->expects($this->exactly(2))
            ->method('getUserData')
            ->withConsecutive([123], [321])
            ->will($this->onConsecutiveCalls($user, false));

        $objectHandler = new ObjectHandler(
            $this->getPhp(),
            $wordpress,
            $this->getObjectMembershipHandlerFactory()
        );
        self::assertEquals($user, $objectHandler->getUser(123));
        self::assertEquals($user, $objectHandler->getUser(123));
        self::assertFalse($objectHandler->getUser(321));
        self::assertFalse($objectHandler->getUser(321));
    }

    /**
     * @group  unit
     * @covers ::getPost()
     */
    public function testGetPost()
    {
        /**
         * @var stdClass $post
         */
        $post = $this->getMockBuilder('\WP_Post')->getMock();
        $post->id = 1;

        $wordpress = $this->getWordpress();

        $wordpress->expects($this->exactly(3))
            ->method('getPost')
            ->withConsecutive([123], [321], [231])
            ->will($this->onConsecutiveCalls($post, null, ['id' => 2]));

        $objectHandler = new ObjectHandler(
            $this->getPhp(),
            $wordpress,
            $this->getObjectMembershipHandlerFactory()
        );

        self::assertEquals($post, $objectHandler->getPost(123));
        self::assertEquals($post, $objectHandler->getPost(123));
        self::assertFalse($objectHandler->getPost(321));
        self::assertFalse($objectHandler->getPost(321));
        self::assertFalse($objectHandler->getPost(231));
        self::assertFalse($objectHandler->getPost(231));
    }

    /**
     * @group  unit
     * @covers ::getTerm()
     */
    public function testGetTerm()
    {
        /**
         * @var stdClass $term
         */
        $term = $this->getMockBuilder('\WP_Term')->getMock();
        $term->id = 1;

        $error = $this->getMockBuilder('\WP_Error')->getMock();

        $wordpress = $this->getWordpress();

        $wordpress->expects($this->exactly(4))
            ->method('getTerm')
            ->withConsecutive([123, ''], [321, 'firstTax'], [231, 'secondTax'], [231])
            ->will($this->onConsecutiveCalls($term, null, ['id' => 2], $error));

        $objectHandler = new ObjectHandler(
            $this->getPhp(),
            $wordpress,
            $this->getObjectMembershipHandlerFactory()
        );

        self::assertEquals($term, $objectHandler->getTerm(123));
        self::assertEquals($term, $objectHandler->getTerm(123));
        self::assertFalse($objectHandler->getTerm(321, 'firstTax'));
        self::assertFalse($objectHandler->getTerm(321, 'firstTax'));
        self::assertFalse($objectHandler->getTerm(231, 'secondTax'));
        self::assertFalse($objectHandler->getTerm(231, 'secondTax'));
        self::assertFalse($objectHandler->getTerm(231));
        self::assertFalse($objectHandler->getTerm(231));
    }

    /**
     * @group   unit
     * @covers  ::getTermByTermTaxonomyId()
     */
    public function testGetTermByTermTaxonomyId()
    {
        $term = $this->getMockBuilder('\WP_Term')->getMock();

        $wordpress = $this->getWordpress();
        $wordpress->expects($this->exactly(3))
            ->method('getTermBy')
            ->withConsecutive(['term_taxonomy_id', 1001], ['term_taxonomy_id', '1002'], ['term_taxonomy_id', 1003])
            ->will($this->onConsecutiveCalls($term, false, ['term_id' => 3]));

        $objectHandler = new ObjectHandler(
            $this->getPhp(),
            $wordpress,
            $this->getObjectMembershipHandlerFactory()
        );

        self::assertSame($term, $objectHandler->getTermByTermTaxonomyId(1001));
        self::assertFalse($objectHandler->getTermByTermTaxonomyId('1002'));
        self::assertFalse($objectHandler->getTermByTermTaxonomyId(1003));
    }

    /**
     * @group   unit
     * @covers  ::getTerm()
     */
    public function testGetTermCacheKey()
    {
        $term = $this->getMockBuilder('\WP_Term')->getMock();

        $wordpress = $this->getWordpress();
        $wordpress->method('getTerm')->will($this->returnCallback(
            function ($id, $taxonomy) use ($term) {
                // Only these exact (id, taxonomy) pairs resolve to a term.
                $resolved = ['10|x' => true, '1|02' => true];
                return isset($resolved[$id . '|' . $taxonomy]) === true ? $term : null;
            }
        ));

        $objectHandler = new ObjectHandler(
            $this->getPhp(),
            $wordpress,
            $this->getObjectMembershipHandlerFactory()
        );

        // Distinct (id, taxonomy) pairs must not collide in the term cache.
        self::assertEquals($term, $objectHandler->getTerm(10, 'x'));
        self::assertFalse($objectHandler->getTerm(20, 'x'));  // same taxonomy, different id
        self::assertFalse($objectHandler->getTerm(10, 'y'));  // same id, different taxonomy
        self::assertEquals($term, $objectHandler->getTerm(1, '02'));
        self::assertFalse($objectHandler->getTerm(10, '2'));  // '1|02' must not collapse into '10|2'
    }

    /**
     * @group   unit
     * @depends testGetPostTypes
     * @covers  ::registeredPostType()
     * @covers ::resetDerivedObjectTypeCaches()
     * @param ObjectHandler $objectHandler
     * @return ObjectHandler
     */
    public function testRegisteredPostType(ObjectHandler $objectHandler): ObjectHandler
    {
        /**
         * @var stdClass|WP_Post_Type $arguments
         */
        $arguments = $this->getMockBuilder('\WP_Post_Type')->getMock();
        $arguments->public = false;

        $expectedResult = [
            'a' => 'a1',
            'b' => 'b1'
        ];

        $objectHandler->registeredPostType('postType', $arguments);
        self::assertEquals($expectedResult, $objectHandler->getPostTypes());

        $arguments->public = true;
        $expectedResult['postType'] = 'postType';

        $objectHandler->registeredPostType('postType', $arguments);
        self::assertEquals($expectedResult, $objectHandler->getPostTypes());

        return $objectHandler;
    }

    /**
     * Registering an object type has to drop the derived caches, otherwise the
     * merged object type lists keep serving the state from before the call.
     *
     * @group   unit
     * @covers  ::registeredPostType()
     * @covers  ::registeredTaxonomy()
     * @covers  ::resetDerivedObjectTypeCaches()
     */
    public function testRegisteringAnObjectTypeResetsTheDerivedCaches()
    {
        $wordpress = $this->getWordpress();
        $wordpress->expects($this->any())
            ->method('getPostTypes')
            ->will($this->returnValue(['c' => 'c1']));
        $wordpress->expects($this->any())
            ->method('getTaxonomies')
            ->will($this->returnValue(['a' => 'a1']));

        $objectHandler = new ObjectHandler(
            $this->getPhp(),
            $wordpress,
            $this->getObjectMembershipHandlerFactory()
        );

        self::assertEquals(['c' => 'c1', 'a' => 'a1'], $objectHandler->getObjectTypes());

        /**
         * @var stdClass|WP_Post_Type $postTypeArguments
         */
        $postTypeArguments = $this->getMockBuilder('\WP_Post_Type')->getMock();
        $postTypeArguments->public = true;
        $objectHandler->registeredPostType('newPostType', $postTypeArguments);

        self::assertArrayHasKey('newPostType', $objectHandler->getObjectTypes());

        $objectHandler->registeredTaxonomy('newTaxonomy', 'objectType', ['public' => true]);

        self::assertArrayHasKey('newTaxonomy', $objectHandler->getObjectTypes());
    }

    /**
     * @group   unit
     * @depends testGetTaxonomies
     * @covers  ::registeredTaxonomy()
     * @param ObjectHandler $objectHandler
     * @return ObjectHandler
     */
    public function testRegisteredTaxonomy(ObjectHandler $objectHandler): ObjectHandler
    {
        $arguments = ['public' => false];
        $expectedResult = [
            'a' => 'a1',
            'b' => 'b1'
        ];

        $objectHandler->registeredTaxonomy('taxonomy', 'objectType', $arguments);
        self::assertEquals($expectedResult, $objectHandler->getTaxonomies());

        $arguments = ['public' => true];
        $expectedResult['taxonomy'] = 'taxonomy';

        $objectHandler->registeredTaxonomy('taxonomy', 'objectType', $arguments);
        self::assertEquals($expectedResult, $objectHandler->getTaxonomies());

        return $objectHandler;
    }

    /**
     * @group   unit
     * @depends testRegisteredPostType
     * @covers  ::isPostType()
     * @param ObjectHandler $objectHandler
     */
    public function testIsPostType(ObjectHandler $objectHandler)
    {
        self::assertTrue($objectHandler->isPostType('postType'));
        self::assertFalse($objectHandler->isPostType('missing'));
    }

    /**
     * @group  unit
     * @covers ::isTaxonomy()
     */
    public function testIsTaxonomy()
    {
        $wordpress = $this->getWordpress();

        $wordpress->expects($this->once())
            ->method('getTaxonomies')
            ->will($this->returnValue(['taxonomyOne' => 'taxonomyOne', 'taxonomyTwo' => 'taxonomyTwo']));

        $objectHandler = new ObjectHandler(
            $this->getPhp(),
            $wordpress,
            $this->getObjectMembershipHandlerFactory()
        );

        self::assertTrue($objectHandler->isTaxonomy('taxonomyOne'));
        self::assertTrue($objectHandler->isTaxonomy('taxonomyTwo'));
        self::assertFalse($objectHandler->isTaxonomy('invalid'));
    }

    /**
     * @group  unit
     * @covers ::getObjectTypes()
     * @return ObjectHandler
     */
    public function testGetObjectTypes(): ObjectHandler
    {
        $taxonomiesReturn = ['a' => 'a1', 'b' => 'b1'];

        $wordpress = $this->getWordpress();

        $wordpress->expects($this->once())
            ->method('getTaxonomies')
            ->with(['public' => true])
            ->will($this->returnValue($taxonomiesReturn));

        $postTypesReturn = ['c' => 'c1', 'd' => 'd1'];

        $wordpress->expects($this->once())
            ->method('getPostTypes')
            ->with(['public' => true])
            ->will($this->returnValue($postTypesReturn));

        $objectHandler = new ObjectHandler(
            $this->getPhp(),
            $wordpress,
            $this->getObjectMembershipHandlerFactory()
        );

        $expectation = [
            'a' => 'a1',
            'b' => 'b1',
            'c' => 'c1',
            'd' => 'd1'
        ];

        self::assertEquals($expectation, $objectHandler->getObjectTypes());
        self::assertEquals($expectation, $objectHandler->getObjectTypes());

        return $objectHandler;
    }

    /**
     * @group   unit
     * @covers  ::getAllObjectTypes()
     * @covers  ::getAllObjectsTypesMap()
     * @covers  ::getObjectMembershipHandlers()
     * @return ObjectHandler
     * @throws Exception
     */
    public function testGetAllObjectTypes(): ObjectHandler
    {
        $php = $this->getPhp();
        $php->expects($this->exactly(9))
            ->method('arrayFill')
            ->withConsecutive(
                [0, 2, 'role'],
                [0, 2, 'term'],
                [0, 2, 'post'],
                [0, 2, 'someObject'],
                [0, 2, 'role'],
                [0, 2, 'user'],
                [0, 2, 'term'],
                [0, 2, 'post'],
                [0, 2, 'someObject']
            )->will($this->returnCallback(function ($startIndex, $numberOfElements, $value) {
                return array_fill($startIndex, $numberOfElements, $value);
            }));

        $wordpress = $this->getWordpress();

        $wordpress->expects($this->any())
            ->method('applyFilters')
            ->with('uam_register_object_membership_handler')
            ->will($this->returnCallback(function ($filter, $objectMembershipHandlers) {
                if ($filter === 'uam_register_object_membership_handler') {
                    $objectMembershipHandlers['someObject'] = $this->getMembershipHandler(
                        ObjectMembershipHandler::class,
                        'someObject',
                        [2]
                    );

                    return $objectMembershipHandlers;
                }

                return [];
            }));

        $postMembershipHandler = $this->getMembershipHandler(PostMembershipHandler::class, 'post', [2]);
        $roleMembershipHandler = $this->getMembershipHandler(RoleMembershipHandler::class, 'role', [2]);
        $termMembershipHandler = $this->getMembershipHandler(TermMembershipHandler::class, 'term', [2]);
        $userMembershipHandler = $this->getMembershipHandler(UserMembershipHandler::class, 'user', [2]);
        $emptyUserMembershipHandler = $this->getMembershipHandler(UserMembershipHandler::class, 'user', [2], []);

        $membershipHandlerFactory = $this->getObjectMembershipHandlerFactory();

        $membershipHandlerFactory->expects($this->any())
            ->method('createPostMembershipHandler')
            ->will($this->returnValue($postMembershipHandler));

        $membershipHandlerFactory->expects($this->any())
            ->method('createRoleMembershipHandler')
            ->will($this->returnValue($roleMembershipHandler));

        $membershipHandlerFactory->expects($this->any())
            ->method('createTermMembershipHandler')
            ->will($this->returnValue($termMembershipHandler));

        $membershipHandlerFactory->expects($this->exactly(2))
            ->method('createUserMembershipHandler')
            ->will($this->onConsecutiveCalls($emptyUserMembershipHandler, $userMembershipHandler));

        $objectHandler = new ObjectHandler(
            $php,
            $wordpress,
            $membershipHandlerFactory
        );

        $expectation = [
            'role' => 'role',
            'otherRole' => 'otherRole',
            'user' => 'user',
            'otherUser' => 'otherUser',
            'term' => 'term',
            'otherTerm' => 'otherTerm',
            'post' => 'post',
            'otherPost' => 'otherPost',
            'someObject' => 'someObject',
            'otherSomeObject' => 'otherSomeObject'
        ];
        $reducedExpectation = $expectation;
        unset($reducedExpectation['user']);
        unset($reducedExpectation['otherUser']);

        self::assertEquals($reducedExpectation, $objectHandler->getAllObjectTypes());

        self::setValue($objectHandler, 'allObjectTypes', null);
        self::setValue($objectHandler, 'allObjectTypesMap', null);
        self::setValue($objectHandler, 'objectMembershipHandlers', null);
        self::assertEquals($expectation, $objectHandler->getAllObjectTypes());

        return $objectHandler;
    }

    /**
     * @group   unit
     * @depends testGetAllObjectTypes
     * @covers  ::getGeneralObjectType()
     * @param ObjectHandler $objectHandler
     * @throws Exception
     */
    public function testGetGeneralObjectType(ObjectHandler $objectHandler)
    {
        self::assertEquals('role', $objectHandler->getGeneralObjectType('role'));
        self::assertEquals('role', $objectHandler->getGeneralObjectType('otherRole'));
        self::assertEquals('user', $objectHandler->getGeneralObjectType('user'));
        self::assertEquals('user', $objectHandler->getGeneralObjectType('otherUser'));
        self::assertEquals('term', $objectHandler->getGeneralObjectType('term'));
        self::assertEquals('term', $objectHandler->getGeneralObjectType('otherTerm'));
        self::assertEquals('post', $objectHandler->getGeneralObjectType('post'));
        self::assertEquals('post', $objectHandler->getGeneralObjectType('otherPost'));
        self::assertEquals('someObject', $objectHandler->getGeneralObjectType('someObject'));
        self::assertEquals('someObject', $objectHandler->getGeneralObjectType('otherSomeObject'));

        self::assertNull($objectHandler->getGeneralObjectType('invalid'));
    }

    /**
     * @group   unit
     * @depends testGetAllObjectTypes
     * @covers  ::isValidObjectType()
     * @param ObjectHandler $objectHandler
     * @throws Exception
     */
    public function testIsValidObjectType(ObjectHandler $objectHandler)
    {
        self::assertTrue($objectHandler->isValidObjectType('role'));
        self::assertTrue($objectHandler->isValidObjectType('otherRole'));
        self::assertTrue($objectHandler->isValidObjectType('user'));
        self::assertTrue($objectHandler->isValidObjectType('otherUser'));
        self::assertTrue($objectHandler->isValidObjectType('term'));
        self::assertTrue($objectHandler->isValidObjectType('otherTerm'));
        self::assertTrue($objectHandler->isValidObjectType('post'));
        self::assertTrue($objectHandler->isValidObjectType('otherPost'));
        self::assertTrue($objectHandler->isValidObjectType('someObject'));
        self::assertTrue($objectHandler->isValidObjectType('otherSomeObject'));
        self::assertFalse($objectHandler->isValidObjectType('invalid'));
    }

    /**
     * @group   unit
     * @depends testGetAllObjectTypes
     * @covers  ::getObjectMembershipHandlers()
     * @covers  ::getObjectMembershipHandler()
     * @param ObjectHandler $objectHandler
     * @throws MissingObjectMembershipHandlerException
     */
    public function testGetObjectMembershipHandler(ObjectHandler $objectHandler)
    {
        $postMembershipHandler = $this->getMembershipHandler(PostMembershipHandler::class, 'post', [2]);
        $roleMembershipHandler = $this->getMembershipHandler(RoleMembershipHandler::class, 'role', [2]);
        $termMembershipHandler = $this->getMembershipHandler(TermMembershipHandler::class, 'term', [2]);
        $userMembershipHandler = $this->getMembershipHandler(UserMembershipHandler::class, 'user', [2]);

        self::assertEquals($postMembershipHandler, $objectHandler->getObjectMembershipHandler('post'));
        self::assertEquals($roleMembershipHandler, $objectHandler->getObjectMembershipHandler('role'));
        self::assertEquals($termMembershipHandler, $objectHandler->getObjectMembershipHandler('term'));
        self::assertEquals($userMembershipHandler, $objectHandler->getObjectMembershipHandler('user'));
    }

    /**
     * @group   unit
     * @depends testGetAllObjectTypes
     * @covers  ::getObjectMembershipHandler()
     * @param ObjectHandler $objectHandler
     * @throws MissingObjectMembershipHandlerException
     */
    public function testGetObjectMembershipHandlerException(ObjectHandler $objectHandler)
    {
        self::expectException(MissingObjectMembershipHandlerException::class);
        self::expectExceptionMessage('Missing membership handler for \'invalid\'.');
        $objectHandler->getObjectMembershipHandler('invalid');
    }
}
