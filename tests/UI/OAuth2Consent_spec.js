/*!
 * Matomo - free/libre analytics platform
 *
 * Screenshot integration tests for the OAuth2 consent screen.
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

describe("OAuth2Consent", function () {
    this.fixture = "Piwik\\Plugins\\OAuth2\\tests\\Fixtures\\OAuth2ConsentFixture";
    this.optionsOverride = {
        'persist-fixture-data': false
    };

    // must match the constants in OAuth2ConsentFixture
    const adminScopeClientId = '11111111111111111111111111111111';
    const readScopeClientId = '22222222222222222222222222222222';
    const redirectUri = 'https://client.example/callback';
    // must match the constants in UiTestCimdDocumentFetcher
    const cimdClientId = 'https://connector.example/oauth/client.json';
    const cimdStoredClientId = 'https://stored-connector.example/client.json';
    const cimdPausedClientId = 'https://paused-connector.example/client.json';
    const cimdRedirectUri = 'https://connector.example/callback';
    const cimdClientName = 'Connector <b>bold</b> & "quoted"';

    before(async function () {
        testEnvironment.pluginsToLoad = ['OAuth2'];
        // the consent screen is only shown to a user signed in to the browser session
        testEnvironment.testUseMockAuth = 0;
        testEnvironment.save();

        await page.goto('?module=Login');
        await page.waitForSelector('#login_form_login', { visible: true });
        await page.type('#login_form_login', superUserLogin);
        await page.type('#login_form_password', superUserPassword);
        await page.evaluate(function () {
            $('#login_form_submit').click();
        });
        await page.waitForNetworkIdle();
        await page.waitForSelector('.pageWrap');
    });

    after(function () {
        testEnvironment.testUseMockAuth = 1;
        testEnvironment.save();
    });

    function authorizeUrl(clientId, scope)
    {
        return '?module=OAuth2&action=authorize&response_type=code'
            + '&client_id=' + clientId
            + '&redirect_uri=' + encodeURIComponent(redirectUri)
            + '&scope=' + encodeURIComponent(scope)
            + '&state=uitest';
    }

    it('should show a scope radio group with the least privileged scope preselected', async function () {
        await page.goto(authorizeUrl(adminScopeClientId, 'matomo:read matomo:write matomo:admin'));
        await page.waitForSelector('.card-authorize', { visible: true });
        await page.waitForSelector('input[name="selected_scope"][value="matomo:admin"]', { visible: true });
        await page.waitForNetworkIdle();

        const radioValues = await page.$$eval('input[name="selected_scope"]', function (inputs) {
            return inputs.map(function (input) { return input.value; });
        });
        expect(radioValues).to.deep.equal(['matomo:read', 'matomo:write', 'matomo:admin']);

        const readIsChecked = await page.$eval('input[name="selected_scope"][value="matomo:read"]', function (input) {
            return input.checked;
        });
        expect(readIsChecked).to.equal(true);

        expect(await page.screenshotSelector('.card-authorize')).to.matchImage('consent_screen_multiple_scopes');
    });

    it('should show a single selectable scope without radio buttons', async function () {
        await page.goto(authorizeUrl(readScopeClientId, 'matomo:read matomo:write matomo:admin'));
        await page.waitForSelector('.card-authorize', { visible: true });
        // the only scope input is hidden here, so wait for the rendered scope instead
        await page.waitForSelector('.scope-list .scope', { visible: true });
        await page.waitForNetworkIdle();

        const radios = await page.$$('.card-authorize input[type="radio"]');
        expect(radios.length).to.equal(0);

        const selectedScope = await page.$eval('input[name="selected_scope"]', function (input) {
            return input.value;
        });
        expect(selectedScope).to.equal('matomo:read');

        expect(await page.screenshotSelector('.card-authorize')).to.matchImage('consent_screen_single_scope');
    });

    it('should show a metadata document client with its host and its name as text', async function () {
        await page.goto('?module=OAuth2&action=authorize&response_type=code'
            + '&client_id=' + encodeURIComponent(cimdClientId)
            + '&redirect_uri=' + encodeURIComponent(cimdRedirectUri)
            + '&code_challenge=' + 'a'.repeat(43)
            + '&code_challenge_method=S256'
            + '&state=uitest');
        await page.waitForSelector('.card-authorize .client-host', { visible: true });
        await page.waitForNetworkIdle();

        expect(await page.$$('.card-authorize .client-name b')).to.have.length(0);
        expect(await page.$eval('.card-authorize .client-name', function (element) {
            return element.textContent;
        })).to.equal(cimdClientName);
        expect(await page.$eval('.card-authorize .client-host', function (element) {
            return element.textContent;
        })).to.contain('connector.example');

        expect(await page.screenshotSelector('.card-authorize')).to.matchImage('consent_screen_metadata_document_client');
    });

    it('should show the redirect host and a warning for a local redirect', async function () {
        await page.goto('?module=OAuth2&action=authorize&response_type=code'
            + '&client_id=' + encodeURIComponent(cimdClientId)
            + '&redirect_uri=' + encodeURIComponent('http://localhost:49152/callback')
            + '&code_challenge=' + 'a'.repeat(43)
            + '&code_challenge_method=S256'
            + '&state=uitest');
        await page.waitForSelector('.card-authorize .client-redirect-warning', { visible: true });
        await page.waitForNetworkIdle();

        expect(await page.$eval('.card-authorize .client-redirect', function (element) {
            return element.textContent;
        })).to.contain('localhost');

        expect(await page.screenshotSelector('.card-authorize')).to.matchImage('consent_screen_local_redirect');
    });

    it('should list a metadata document client without an edit action', async function () {
        await page.goto('?module=OAuth2&action=index&idSite=1&period=day&date=2024-01-01');
        await page.waitForSelector('.oauth2-admin-list table', { visible: true });
        await page.waitForNetworkIdle();

        const row = await page.evaluateHandle(function (clientId) {
            return Array.from(document.querySelectorAll('.oauth2-admin-list tbody tr')).find(function (tr) {
                return tr.textContent.indexOf(clientId) !== -1;
            });
        }, cimdStoredClientId);

        expect(await row.evaluate(function (tr) {
            return tr.querySelectorAll('td b').length;
        })).to.equal(0);
        expect(await row.evaluate(function (tr) {
            return tr.querySelector('td').textContent.trim();
        })).to.equal(cimdClientName);
        expect(await row.evaluate(function (tr) {
            return !!tr.querySelector('.icon-edit');
        })).to.equal(false);
        expect(await row.evaluate(function (tr) {
            return !!tr.querySelector('.icon-pause') && !!tr.querySelector('.icon-delete');
        })).to.equal(true);
        expect(await row.evaluate(function (tr) {
            return tr.querySelector('.metadata-fetched-at').textContent;
        })).to.contain('2024-01-01 10:00:00');

        // a paused client has no owner by design, so it can be resumed
        const pausedRow = await page.evaluateHandle(function (clientId) {
            return Array.from(document.querySelectorAll('.oauth2-admin-list tbody tr')).find(function (tr) {
                return tr.textContent.indexOf(clientId) !== -1;
            });
        }, cimdPausedClientId);
        expect(await pausedRow.evaluate(function (tr) {
            return !!tr.querySelector('.icon-play');
        })).to.equal(true);
    });

    it('should show the right text in the delete dialog of each client', async function () {
        async function openDeleteDialog(clientId) {
            await page.evaluate(function (id) {
                Array.from(document.querySelectorAll('.oauth2-admin-list tbody tr')).find(function (tr) {
                    return tr.textContent.indexOf(id) !== -1;
                }).querySelector('.icon-delete').click();
            }, clientId);
            await page.waitForSelector('.confirm-password-modal.open', { visible: true });
            await page.waitForTimeout(500);

            return page.$eval('.confirm-password-modal.open .modal-text', function (element) {
                return { heading: !!element.querySelector('h2'), help: !!element.querySelector('p') };
            });
        }

        async function cancelDeleteDialog() {
            await page.evaluate(function () {
                document.querySelector('.confirm-password-modal.open .modal-no').click();
            });
            await page.waitForFunction(function () {
                return !document.querySelector('.confirm-password-modal.open');
            });
            await page.waitForTimeout(500);
        }

        expect(await openDeleteDialog(cimdStoredClientId)).to.deep.equal({ heading: false, help: true });
        await cancelDeleteDialog();
        expect(await openDeleteDialog(adminScopeClientId)).to.deep.equal({ heading: true, help: false });
        await cancelDeleteDialog();
    });
});
