# Changelog

Copied by the build from the <CHANGES> block of unraid-bulkhead.plg; edit the .plg, not this file.

## 2026.12.14a
- First public release, on GitHub. Install: Plugins, Install Plugin, with the address in the README; updates arrive through Plugins, Check for updates.
- Every feature starts in observe, the early OOM killer included: it logs what it would end and ends nothing until you switch it to enforce on the Settings tab.
- Memshield is now Bulkhead, named after a ship's bulkheads, which keep one leak from sinking the whole ship. New names: Utilities, Bulkhead; the command bulkhead; the log /var/log/bulkhead.log; settings in /boot/config/plugins/unraid-bulkhead.
- Installing Bulkhead on a server with Memshield moves it over: Memshield's own stop puts back every value it changed, its settings (every mode as it was), caps and history are copied into Bulkhead's folder, Memshield is removed by the plugin manager (its .plg goes to plugins-removed), and Bulkhead starts with the same settings. If a step fails before Memshield is removed, Memshield is started again and Bulkhead is not. If one fails after it (a file of the old folder without a checked copy), the install says what is left and stops without starting Bulkhead; installing Bulkhead again carries on from there.
