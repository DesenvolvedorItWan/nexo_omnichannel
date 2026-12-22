param([switch]$CodeRace,[switch]$CampaignRace,[ValidateSet('ON','OFF')][string]$Rcsi='ON')
$ErrorActionPreference='Stop'
Set-Location "$PSScriptRoot/../.."
$lab='NexoLab'+[guid]::NewGuid().ToString('N').Substring(0,12)
$target=$lab+'R'
$env:LAB_KEY='base64:'+ (php -r 'echo base64_encode(random_bytes(32));')
function Invoke-LabSql([string]$query) {
    sqlcmd -E -C -S localhost -b -Q "SET NOCOUNT ON; $query"
    if($LASTEXITCODE){throw 'SQL lab failed'}
}
function Invoke-LabStage([string]$database,[string]$stage){
    php tests/ops/exercise.php $database $stage
    if($LASTEXITCODE){throw "Lab failed in $stage"}
}
$created=$false
$restored=$false
try {
    Invoke-LabSql "CREATE DATABASE [$lab]"
    $created=$true
    Invoke-LabSql "ALTER DATABASE [$lab] SET READ_COMMITTED_SNAPSHOT $Rcsi"
    if ($CodeRace) { Invoke-LabStage $lab codes; return }
    Invoke-LabStage $lab seed
    if ($CampaignRace) { Invoke-LabStage $lab race; return }
    Invoke-LabStage $lab run
    Invoke-LabStage $lab verify
    $backup="DECLARE @bak nvarchar(512)=CONVERT(nvarchar(400),SERVERPROPERTY('InstanceDefaultBackupPath'))+N'\$lab.bak';"
    Invoke-LabSql "$backup BACKUP DATABASE [$lab] TO DISK=@bak WITH COPY_ONLY,CHECKSUM;"
    $timer=[Diagnostics.Stopwatch]::StartNew()
    Invoke-LabSql "$backup RESTORE VERIFYONLY FROM DISK=@bak WITH CHECKSUM; DECLARE @data nvarchar(512)=CONVERT(nvarchar(400),SERVERPROPERTY('InstanceDefaultDataPath'))+N'$target.mdf', @log nvarchar(512)=CONVERT(nvarchar(400),SERVERPROPERTY('InstanceDefaultLogPath'))+N'$($target)_log.ldf'; RESTORE DATABASE [$target] FROM DISK=@bak WITH CHECKSUM,MOVE '$lab' TO @data,MOVE '$($lab)_log' TO @log;"
    $restored=$true
    Invoke-LabSql "DBCC CHECKDB([$target]) WITH NO_INFOMSGS, ALL_ERRORMSGS"
    Invoke-LabStage $target verify
    Write-Output "restore_check_ms=$($timer.ElapsedMilliseconds) synthetic_backup=$lab.bak"
} finally {
    Remove-Item Env:LAB_KEY
    if($restored){Invoke-LabSql "DROP DATABASE [$target]"}
    if($created){Invoke-LabSql "DROP DATABASE [$lab]"}
}
