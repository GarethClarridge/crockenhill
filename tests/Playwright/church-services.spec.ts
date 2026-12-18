import { test, expect } from './fixtures/visual';

// Match the fixed service in SermonSeeder rather than whichever service is first.
const SEED_YEAR = '2024';
const SEED_SERVICE_PATH = '/church/services/2024-11-24/morning';

// The visual seed provides this verified account; login is only a screenshot precondition.
test.beforeEach(async ({ stablePage }) => {
  await stablePage.goto('/login');
  await stablePage.locator('#email').fill('admin@crockenhill.org');
  await stablePage.locator('#password').fill('password');
  await stablePage.getByRole('button', { name: 'Log in', exact: true }).click();
  await stablePage.waitForURL('**/church/members');
});

test('church services archive', async ({ stablePage }) => {
  await stablePage.goto('/church/services');
  await expect(stablePage.getByRole('link', { name: SEED_YEAR, exact: true })).toBeVisible();
  await expect(stablePage).toHaveScreenshot('church-services-index.png', {
    fullPage: true,
  });
});

test('church service detail', async ({ stablePage }) => {
  await stablePage.goto('/church/services');

  const yearLink = stablePage.getByRole('link', { name: SEED_YEAR, exact: true });
  const yearHref = await yearLink.getAttribute('href', { timeout: 5000 });
  expect(yearHref, 'the seeded year should be listed in the archive').toBeTruthy();
  await stablePage.goto(yearHref!);

  const serviceLink = stablePage.getByRole('link', { name: 'View service', exact: true })
    .and(stablePage.locator(`a[href$="${SEED_SERVICE_PATH}"]`));
  const serviceHref = await serviceLink.getAttribute('href', { timeout: 5000 });
  expect(serviceHref, 'the seeded morning service should be listed for 2024').toBeTruthy();
  await stablePage.goto(serviceHref!);
  await expect(stablePage.getByRole('heading', { name: 'Public service order' })).toBeVisible();

  await expect(stablePage).toHaveScreenshot('church-service-detail.png', {
    fullPage: true,
  });
});
