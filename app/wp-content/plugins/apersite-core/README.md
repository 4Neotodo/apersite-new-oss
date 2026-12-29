# Apersite Core

This is the site's single functionality plugin. It registers the authoritative
Album, Media/Attachment, and Comment schema, the public G3D comment API,
provider-neutral G3E media URL resolution, and explicit WP-CLI commands.

```text
wp aper schema status|migrate|rollback
wp aper fixture load|verify --file=/workspace/tests/fixtures/g2-content-fixture.json
wp aper comments search [--scope=media|site|all]
wp aper comments plan --ids=1,2 --reason=spam --file=/safe/path/plan.json
wp aper comments apply --file=/safe/path/plan.json
wp aper media status
wp aper media resolve fixtures/aa/hash/original.jpg --native=https://native.example/file.jpg
```

The plugin does not configure Turnstile or edge rate limits and does not perform
production comment/media migration. Offline object publication is owned by
`tools/media-publish/media_publish.py`; real R2 writes remain an authorized
target-environment task.
