**Bulkhead**

Keeps the server reachable when memory runs out: a memory cap for Docker, caps for plugin daemons, a reserve for SSH and the web GUI, and an early OOM killer that acts before the system freezes. Records a memory timeline and explains what grows.
