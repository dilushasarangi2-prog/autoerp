# HR contrast under the system theme

The application shell uses light backgrounds. The browser's dark preference independently enabled Tailwind's dark text styles, producing light text on white surfaces. Chrome reproduced a 1.1:1 contrast ratio on the employee credential heading and found additional failures in credential rows and biometric device codes.

`resources/css/app.css` now uses the application's light color scheme for native controls and scopes dark utilities to an explicit theme class. The browser's preference alone no longer mixes color schemes within a screen. [Tailwind theme guidance](https://tailwindcss.com/docs/dark-mode#toggling-dark-mode-manually) · [W3C contrast guidance](https://www.w3.org/WAI/WCAG22/Understanding/contrast-minimum.html)

## Verification

- The production Vite build and `git diff --check` passed.
- With the browser reporting a dark system preference, Chrome confirmed the app's configured color scheme and axe reported zero violations across six employee, credential, biometric-device, roster, and payroll setup states.
- A separate Chrome run covered all 14 registered HR and payroll route patterns, including master-data views and tabs. At 320 CSS pixels the pages fit the viewport. Axe reported zero violations across 54 states, and the attendance desktop view and payslip print view also rendered.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
