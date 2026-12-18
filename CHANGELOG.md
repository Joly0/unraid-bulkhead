# Changelog

Copied by the build from the <CHANGES> block of unraid-bulkhead.plg; edit the .plg, not this file.

## 2026.12.18a
- Author shown as luuvasara (was "Bulkhead project").
- The Plugins page shows the name Bulkhead and its description, not the plugin ID: the package now has its README.

## 2026.12.16a
- Docker cap: new default "auto". It works out what Docker can have from what the host needs: RAM, minus Shmem and kernel memory outside Docker, minus memory of VMs, minus a reserve for the host and the early OOM kill threshold. Settings shows the sum. VM memory that is also shared memory counts once. Never under a quarter of RAM. A value you saved earlier (75% was the default before) stays as it is.
- Caps suggestions leave out a peak that came within an hour of a kill, a would-kill or a no-victim event, because that peak is the runaway, not the normal size. An incident shortly before midnight also leaves out the next day's maximum. The reason under each suggestion names the peak that was left out.
- Status shows the last 24 hours: which container grew fastest, by how much per hour and when, and the highest Docker use against its cap as it is now. The day of samples is read in one pass, so a short sample interval with many containers stays within PHP's memory.
- Status says when samples stopped for a while: with high memory pressure (PSI full avg10) before or after the gap, or on a kernel without PSI little available memory, the server was most likely frozen; a kill at the end of the gap is named. After a change of the sample interval, the older samples at their own spacing are not counted as gaps.
- Early OOM killer: before it ends a process it now reads the process again after opening it, and ends it only if it is still the one it chose (same start time, same cgroup, same program, still not protected). The program is compared by the executable file itself, not by its command line. For a pool of workers, each worker is read again the same way, and the pool is left alone when its master process ended in the meantime. A process number that was reused between the choice and the kill is left alone and logged. This gap was in the killer since its first release and is closed in this one.

## 2026.12.14b
- Clearer install steps in the README.
- Shorter README introduction.

## 2026.12.14a
- First public release, on GitHub. Install: in the Unraid web interface go to Plugins, then Install Plugin, paste the address from the README into "Enter URL of remote plugin file or local plugin file" and click Install. Updates arrive through Plugins, Check for updates.
- Every feature starts in observe, the early OOM killer included: it logs what it would end and ends nothing until you switch it to enforce on the Settings tab.
