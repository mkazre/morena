# Page specs

Source for the generated class-based pages (finance, records, workspace, inspections…). Each `<folder>__<Page>.page`
has `@@crumb`, `@@actions`, `@@body` and `@@script` sections. Regenerate after editing:

```
node deploy/gen-pages.js backend/public deploy/page-specs
```

The generator copies the sidebar from `backend/public/admin/Users.html`. Icons: `node deploy/build-icons.js backend/public`
(writes `assets/icons.js` and `assets/icons.css`).
