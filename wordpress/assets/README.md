# wordpress.org assets

These files are **not** part of the plugin zip. After the plugin is approved and SVN access
arrives, they go in the repository's top-level `/assets` directory — not in `trunk/` and not
in `tags/`:

    svn co https://plugins.svn.wordpress.org/code-pulse
    cp assets/screenshot-*.png code-pulse/assets/
    svn add code-pulse/assets/*
    svn ci -m "Add screenshots"

The captions live in the `== Screenshots ==` section of `code-pulse/readme.txt`, in the same
order as the file numbers.

Both screenshots are real captures of the plugin running on a WordPress 7.1.5 install, not
mock-ups.
