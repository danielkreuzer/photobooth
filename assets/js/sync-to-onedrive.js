/*eslint no-unreachable: "warn"*/

/* This script needs to be run from within the photobooth directory */

/* Imports */
const { execSync, spawn } = require('child_process');
const fs = require('fs');
const path = require('path');

const log = (...optionalParams) => {
    const currentDate = new Date();
    const formattedDate = currentDate.toISOString().replace(/T/, ' ').replace(/\..+/, '');
    console.log('[' + formattedDate + `][synctoonedrive][DEBUG] ${process.pid}:`, ...optionalParams);
};

const fatal = (...optionalParams) => {
    log(...optionalParams);
    log('Shutdown');
    throw new Error('Failed to execute the code');
};

if (process.platform === 'win32') {
    fatal('Windows is not supported.');
}

class SyncToOneDrive {
    constructor() {
        this.validateRclone();
        this.config = this.fetchConfig();
        if (!this.config.synctoonedrive || !this.config.synctoonedrive.enabled) {
            fatal('Sync to OneDrive is disabled.');
        }
        this.environment = this.fetchEnvironment();

        this.rcloneProcess = null;
        this.intervalInSeconds = Number(this.config.synctoonedrive.interval);
        this.intervalInMilliseconds = this.intervalInSeconds * 1000;
        this.source = this.environment.absoluteFolders.images;
        this.remote = this.config.synctoonedrive.remote;
        this.targetFolder = this.config.synctoonedrive.target_folder;
        this.includeThumbs = Boolean(this.config.synctoonedrive.include_thumbs);

        if (!this.remote || !this.targetFolder) {
            fatal('rclone remote or target folder not configured.');
        }

        log('Sync to OneDrive starting...');
        log('Interval: ' + this.intervalInSeconds + 's');
        log('Source: ' + this.source);
        log('Remote: ' + this.remote + ':' + this.targetFolder);

        this.validateRemote();
        this.createProcessFile();
        this.start();
    }

    validateRclone() {
        try {
            execSync('command -v rclone', { stdio: 'ignore' });
        } catch (err) {
            log(err.message);
            fatal('Error: rclone is not installed. Run: sudo -v ; curl https://rclone.org/install.sh | sudo bash');
        }
    }

    validateRemote() {
        try {
            const remotes = execSync('rclone listremotes', { encoding: 'utf8' });
            const remoteName = this.remote.endsWith(':') ? this.remote : this.remote + ':';
            if (!remotes.split('\n').map((r) => r.trim()).includes(remoteName)) {
                fatal(
                    'rclone remote "' + this.remote + '" not configured. ' +
                    'Run "rclone config" as the user that runs the photobooth and follow the OneDrive setup steps.'
                );
            }
        } catch (err) {
            log('Failed to list rclone remotes: ' + err.message);
            throw err;
        }
    }

    start() {
        try {
            this.sync();
        } catch (err) {
            log(err.message);
            log('Retry in ' + this.intervalInSeconds + 's');
            setTimeout(() => {
                this.start();
            }, this.intervalInMilliseconds);
        }
    }

    sync() {
        if (!fs.existsSync(this.source)) {
            throw new Error('Folder ' + this.source + ' does not exist!');
        }

        const destination = this.remote + ':' + this.targetFolder;
        const args = ['copy', this.source, destination, '--transfers=2', '--checkers=4', '--low-level-retries=2'];

        if (!this.includeThumbs) {
            args.push('--exclude', 'thumbs/**');
        }

        log('Starting rclone copy ' + this.source + ' -> ' + destination);
        log('Executing: rclone ' + args.join(' '));

        this.rcloneProcess = spawn('rclone', args, {
            stdio: ['ignore', 'pipe', 'pipe']
        });

        this.rcloneProcess.stdout.on('data', (data) => {
            log('[rclone] ' + data.toString().trim());
        });
        this.rcloneProcess.stderr.on('data', (data) => {
            log('[rclone-err] ' + data.toString().trim());
        });

        this.rcloneProcess.on('error', (err) => {
            this.rcloneProcess = null;
            log('rclone process error: ' + err.message);
            setTimeout(() => {
                this.start();
            }, this.intervalInMilliseconds);
        });

        this.rcloneProcess.on('exit', (code) => {
            this.rcloneProcess = null;
            log('Sync finished with exit code ' + code + '. Next run in ' + this.intervalInSeconds + 's');
            setTimeout(() => {
                this.start();
            }, this.intervalInMilliseconds);
        });
    }

    stop() {
        log('Sync to OneDrive stopped...');
        process.exit();
    }

    async handleSignal(signal) {
        log('Termination requested through ' + signal);

        if (this.rcloneProcess) {
            log('rclone in progress - waiting for termination for max 60 seconds');
            setTimeout(() => {
                log('rclone seems stale, terminate child process (SIGKILL)');
                if (this.rcloneProcess) {
                    this.rcloneProcess.kill('SIGKILL');
                    this.rcloneProcess = null;
                }
            }, 60000);

            const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

            while (this.rcloneProcess) {
                await sleep(1000);
            }
        }

        this.stop();
    }

    fetchConfig() {
        try {
            const cmd = 'bin/photobooth photobooth:config:list json';
            const output = execSync(cmd).toString();
            return JSON.parse(output);
        } catch (err) {
            fatal('Unable to load photobooth config', err);
        }
    }

    fetchEnvironment() {
        try {
            const cmd = 'bin/photobooth photobooth:environment:list json';
            const output = execSync(cmd).toString();
            return JSON.parse(output);
        } catch (err) {
            fatal('Unable to load photobooth environment', err);
        }
    }

    createProcessFile() {
        const processFilename = path.join(this.environment.absoluteFolders.var, 'run/synctoonedrive.pid');
        try {
            fs.writeFileSync(processFilename, parseInt(process.pid, 10).toString(), { flag: 'w' });
            log(`Process file created successfully: ${processFilename}`);
        } catch (err) {
            fatal(`Failed to create the process file: ${processFilename} - ${err.message}`);
        }
    }
}

const syncToOneDrive = new SyncToOneDrive();

['SIGTERM', 'SIGHUP', 'SIGINT'].forEach((term) =>
    process.on(term, () => {
        syncToOneDrive.handleSignal(term);
    })
);
