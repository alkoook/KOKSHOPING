<?php

it('loads the branch two visual identity only for the trusted installation configuration', function (string $installation, string $host, bool $isBranchTwo) {
    config(['kokshoping.installation' => $installation]);

    $response = $this->withServerVariables(['HTTP_HOST' => $host])->get('/login')->assertOk();

    if ($isBranchTwo) {
        $response->assertSee('data-installation="branch2"', false)
            ->assertSee('branch2-navy-champagne-', false);
    } else {
        $response->assertDontSee('data-installation="branch2"', false)
            ->assertDontSee('branch2-navy-champagne-', false);
    }
})->with([
    ['branch1', 'branch2.kokilo-sy.com', false],
    ['branch2', 'kokilo-sy.com', true],
]);
