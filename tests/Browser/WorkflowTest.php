<?php

declare(strict_types=1);

use Pest\Browser\Api\AwaitableWebpage;

/**
 * Type into a step's field and wait until the server has received the value.
 */
function enter($page, string $field, string $value)
{
    return $page->fill($field, $value)->assertSee("Saved: {$value}");
}

/**
 * Fill in a step, continue, and wait for the next page.
 */
function complete($page, string $field, string $value, string $nextPath)
{
    return enter($page, $field, $value)->press('Continue')->assertPathIs($nextPath);
}

test('a visitor fills in every step and reaches the finish page', function () {
    $page = visit('/shop/apple/order')->assertPathIs('/shop/apple/order/name');

    complete($page, 'name', 'Ada', '/shop/apple/order/email');
    complete($page, 'email', 'ada@example.test', '/shop/apple/order/city');
    complete($page, 'city', 'London', '/done')
        ->assertSee('All done')
        ->assertNoJavaScriptErrors();
});

test('a component without attributes saves its state and continues', function () {
    $page = visit('/feedback')->assertPathIs('/feedback/comment');

    complete($page, 'comment', 'Works', '/done')
        ->assertSee('All done')
        ->assertNoJavaScriptErrors();
});

test('back returns through the steps and stops at the first', function () {
    $page = visit('/shop/apple/order');

    complete($page, 'name', 'Ada', '/shop/apple/order/email');
    complete($page, 'email', 'ada@example.test', '/shop/apple/order/city');

    $page->press('Back')->assertPathIs('/shop/apple/order/email')->assertValue('email', 'ada@example.test');
    $page->press('Back')->assertPathIs('/shop/apple/order/name')->assertValue('name', 'Ada');
    $page->press('Back')
        ->assertSee('Back pressed: 1')
        ->assertPathIs('/shop/apple/order/name')
        ->assertNoJavaScriptErrors();
});

test('a reload keeps the data that was entered', function () {
    $page = visit('/shop/apple/order');

    enter($page, 'name', 'Ada')
        ->refresh()
        ->assertPathIs('/shop/apple/order/name')
        ->assertValue('name', 'Ada')
        ->assertNoJavaScriptErrors();
});

test('opening a later step directly redirects to the first unfinished step', function () {
    $page = visit('/shop/apple/order/city')->assertPathIs('/shop/apple/order/name');

    complete($page, 'name', 'Ada', '/shop/apple/order/email');

    $page->navigate('/shop/apple/order/city')
        ->assertPathIs('/shop/apple/order/email')
        ->assertSee('Email')
        ->assertNoJavaScriptErrors();
});

test('a guest who logs in halfway keeps their progress', function () {
    $page = visit('/shop/apple/order');

    complete($page, 'name', 'Ada', '/shop/apple/order/email');

    $page->navigate('/login')
        ->press('Log in')
        ->assertPathIs('/shop/apple/order/email')
        ->assertSee('Logged in as Ada')
        ->navigate('/shop/apple/order/name')
        ->assertValue('name', 'Ada')
        ->assertNoJavaScriptErrors();
});

test('two tabs on different products keep separate data', function () {
    $apple = visit('/shop/apple/order')->assertPathIs('/shop/apple/order/name');

    // visit() starts a new browser context; a second tab has to share this one's cookies.
    $url = str_replace('/apple/', '/pear/', $apple->url());
    $pear = new AwaitableWebpage($apple->page()->context()->newPage()->goto($url), $url);
    $pear->assertPathIs('/shop/pear/order/name');

    complete($apple, 'name', 'Ada', '/shop/apple/order/email');

    $pear->assertValue('name', '');
    complete($pear, 'name', 'Bea', '/shop/pear/order/email');

    $apple->refresh()->assertPathIs('/shop/apple/order/email')
        ->navigate('/shop/apple/order/name')->assertValue('name', 'Ada')
        ->assertNoJavaScriptErrors();
    $pear->navigate('/shop/pear/order/name')->assertValue('name', 'Bea')
        ->assertNoJavaScriptErrors();
});

test('a resume link restores a guest in another browser without sharing later changes', function () {
    $first = visit('/shop/apple/order');

    complete($first, 'name', 'Ada', '/shop/apple/order/email');
    $first->press('Share')->assertSeeIn('#resume-link', 'signature=');

    // A new visit() is a new browser context, with its own cookies.
    $second = visit(trim($first->text('#resume-link')))
        ->assertPathIs('/shop/apple/order/email')
        ->navigate('/shop/apple/order/name')
        ->assertValue('name', 'Ada');

    complete($second, 'name', 'Bea', '/shop/apple/order/email');

    $first->navigate('/shop/apple/order/name')
        ->assertValue('name', 'Ada')
        ->assertNoJavaScriptErrors();
    $second->assertNoJavaScriptErrors();
});
