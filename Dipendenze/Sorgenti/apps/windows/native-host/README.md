# Native Messaging Host

La registrazione `com.rpsuite.browser_bridge.json` collega Chrome al Native Host. `Prepare-Installed-M11.ps1` imposta il percorso durante l'installazione Windows. La chiave pubblica del manifest Chrome fissa l'ID dell'estensione e lo script di rilascio verifica che corrisponda a `allowed_origins`.

La base Windows include `rpsuite-browser-native-host-r76.exe`, con SHA-256 `596fdaf59c3d20aa690bf390bcbb9b0665575051e5624fa645620f92163b7bd2`. La ricetta di rilascio recupera il binario da una base verificata. La sorgente di questa revisione deve ancora essere recuperata.
