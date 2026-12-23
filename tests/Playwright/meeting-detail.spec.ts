import { test, expect } from './fixtures/visual';

test('meeting detail', async ({ stablePage }) => {
  await stablePage.goto('/community');

  const firstMeetingLink = stablePage
    .locator('a[href*="/community/"]')
    .filter({ hasNot: stablePage.locator('[href$="/community"]') })
    .first();

  const href = await firstMeetingLink.getAttribute('href');
  expect(href, 'expected at least one meeting link on /community').toBeTruthy();

  await stablePage.goto(href!);

  // Related pages on meeting routes leave out seasonal pages whose date has
  // passed, so both the *content* and the *height* of the section depend on
  // the day of the run. Hide it outright so the rest of the page (header,
  // info card, footer) is what the snapshot enforces.
  await stablePage.addStyleTag({
    content: '[data-testid="related-pages"] { display: none !important; }',
  });

  await expect(stablePage).toHaveScreenshot('meeting-detail.png', {
    fullPage: true,
  });
});
