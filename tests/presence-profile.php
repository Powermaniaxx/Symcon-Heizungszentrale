<?php
// Real decision/control methods, simulated Symcon variables and CCU only.
require dirname(__DIR__).'/Center/rules.php';
require dirname(__DIR__).'/Center/learning.php';
$source=file_get_contents(dirname(__DIR__).'/Center/module.php');$methods='';
foreach(['Decision','Control','Refresh','Fail','ReadDeviceProfile'] as $name) {
    if (!preg_match('/    (?:private|public) function '.$name.'\([^\n]*\n    \{.*?(?=\n    (?:private|public) function )/s',$source,$match)) throw new Exception('Missing method '.$name);
    $methods.=str_replace('private function '.$name,'public function '.$name,$match[0]);
}
function check($v,$message) {if(!$v) throw new Exception($message);}
$values=[100=>true,200=>3];$customAction=1;$profiles=[1=>3,2=>3];$writes=[];$failRoom=0;
function IPS_VariableExists($id) {return isset($GLOBALS['values'][$id]);}
function GetValue($id) {return $GLOBALS['values'][$id];}
function SetValue($id,$value) {$GLOBALS['values'][$id]=$value;}
function IPS_GetVariable($id) {return ['VariableCustomAction'=>$GLOBALS['customAction']];}
function IPS_SemaphoreEnter($key,$timeout) {return true;}
function IPS_SemaphoreLeave($key) {}
function hpRpc($method,$args) {
    global $profiles,$writes,$failRoom;
    if ((int)$args[0]===$failRoom) throw new Exception('Device offline');
    if ($method==='getParamsetDescription') return [];
    if ($method==='getValue'&&$args[1]==='ACTIVE_PROFILE') return $profiles[$args[0]];
    if ($method==='setValue'&&$args[1]==='ACTIVE_PROFILE') {$writes[]=$args;$profiles[$args[0]]=$args[2];return true;}
    throw new Exception('Unexpected RPC');
}
class PresenceBoundary {
    public int $InstanceID=1;
    public array $state=['managedProfile'=>2];
    public string $mode='winter';
    public bool $active=true,$testing=false;
    public string $status='';
    public function ReadAttributeBoolean($key) {return $key==='TestMode'?$this->testing:$this->active;}
    public function ReadAttributeString($key) {return $this->mode;}
    public function WriteAttributeString($key,$v) {if($key==='Status')$this->status=$v;}
    public function ReadPropertyInteger($key) {return ['PresenceVariable'=>100,'CentralProfileVariable'=>200][$key]??0;}
    public function State() {return $this->state;}
    public function StoreState($v) {$this->state=$v;}
    public function UpdateSeasonGate() {}
    public function SeasonDecision() {return ['season'=>'winter','reason'=>'Winter'];}
    public function Templates() {return [];}
    public function Zones() {return [1=>['Wohnzimmer'],2=>['Schlafzimmer']];}
    public function Plan($t,$r,$s) {return [[[0,20]]];}
    public function RuntimePlan($r,$s,$live) {return ['plan'=>[[[0,20]]]];}
    public function ObserveLearning($r,$s) {}
    public function Hash($p) {return hash('sha256',json_encode($p));}
    public function Transfer($r,$s,$unused,$plan) {$this->state['sent'][$r][$s==='away'?3:2]=['hash'=>$this->Hash($plan)];}
    public function Address($r) {return $r;}
    public function RecordControlHistory($r,$s,$runtime,$changed) {}
    public function Configured() {return true;}
    public function SampleWeather() {}
    public function ResumeAfterStartup() {}
    public function View() {return [];}
    public function SendView($v) {}
    public function Simulate() {}
}
eval('class PresenceHarness extends PresenceBoundary {private const SEASONS=["winter"=>"Winter","away"=>"Abwesenheit"];'.$methods.'}');
$m=new PresenceHarness();
$m->Refresh();
check($profiles===[1=>2,2=>2]&&$values[200]===2,'Present winter must restore device profile 2 despite external status 3');
check(count($writes)===2,'Both devices switch once');
$m->Refresh();check(count($writes)===2,'Stable presence must not repeat profile writes');
$values[100]=false;$m->Refresh();
check($profiles===[1=>3,2=>3]&&$values[200]===3,'Absent winter must use profile 3');
$values[100]=true;$m->Refresh();
check($profiles===[1=>2,2=>2]&&$values[200]===2,'Return must restore normal profile');
$m->mode='auto';$m->state['seasonGate']=['season'=>'winter'];$values[100]=false;$m->Refresh();
check($profiles===[1=>3,2=>3],'Automatic winter absence');
$values[100]=true;$m->Refresh();check($profiles===[1=>2,2=>2],'Automatic winter return');
$values[200]=3;$customAction=42;$before=$writes;$m->Refresh();
check($writes===$before&&$values[200]===3&&str_contains($m->status,'Bedienaktion'),'Competing controller must remain protected');
$customAction=1;$profiles=[1=>3,2=>3];$failRoom=1;$m->Refresh();
check($profiles[1]===3&&$profiles[2]===2&&isset($m->state['controlErrors'][1]),'Offline device must not block healthy room return');
$failRoom=0;$m->Refresh();check($profiles===[1=>2,2=>2]&&$m->state['controlErrors']===[],'Recovered device returns to normal');
$m->active=false;$values[100]=false;$before=$writes;$m->Refresh();check($writes===$before,'Personal pause respected');
$m->active=true;$m->testing=true;$m->Refresh();check($writes===$before,'Test mode must not switch real profiles');
echo "OK: winter presence/absence/return, central status recovery, conflicting action, device errors, pause and test mode.\n";
