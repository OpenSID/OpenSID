import { test, expect } from '@playwright/test';

/**
 * OpenSID/OpenSID#12481 dan #12482: halaman publik yang memakai kelas/rute modul Anjungan
 * tanpa penjaga berakhir 500 pada instalasi tanpa add-on tersebut.
 */
test.describe('Halaman publik tanpa add-on Anjungan', () => {
  for (const path of ['/layanan-mandiri', '/kehadiran', '/kehadiran/masuk', '/kehadiran/masuk-ektp']) {
    test(`${path} tidak error`, async ({ page }) => {
      const response = await page.goto(path);
      expect(response?.status()).toBeLessThan(400);
    });
  }
});
