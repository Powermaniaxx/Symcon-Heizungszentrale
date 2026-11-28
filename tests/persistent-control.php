<?php
// Exercise production control/transfer/refresh methods against a fake CCU boundary.
// No HTTP calls or actual heating devices are used.
$source=file_get_contents(dirname(__DIR__).'/Center/module.php');
$methods='';
foreach (['Control','Transfer','Refresh','Fail','ReadDeviceProfile'] as $name) {
    if (!preg_match('/    (?:private|public) function '.$name.'\([^\n]*\n    \{.*?(?=\n    (?:private|public) function )/s',$source,$match)) throw new Exception('Method missing: '.$name);
    $methods.=str_replace('private function '.$name,'public function '.$name,$match[0]);
}
function check($value,$message) {if (!$value) throw new Exception($message);}
function IPS_VariableExists($id) {return false;}
function IPS_SemaphoreEnter($name,$timeout) {return true;}
function IPS_SemaphoreLeave($name) {}
function scValidatePlan($plan) {return $plan;}
function hvToDevice($plan,$slot,$description) {return ['TEMP'=>$plan[0][0][1]];}
$devices=[1=>['TEMP'=>16],2=>['TEMP'=>16],3=>['TEMP'=>16]];
$writes=[];$failReadback=true;$afterWrite=[];
function hpRpc($method,$args) {
    global $devices,$writes,$failReadback,$afterWrite,$m;
    check($m->active,'Device operations must never transiently disable control');
    $room=(int)$args[0];
    if ($method==='getParamsetDescription') return [];
    if ($method==='getParamset') {
        if ($room===1&&$failReadback&&!empty($afterWrite[1])) throw new Exception('readback timeout');
        return $devices[$room];
    }
    if ($method==='putParamset') {$devices[$room]=$args[2];$writes[]=$room;$afterWrite[$room]=true;return true;}
    if ($method==='getValue') return 2;
    throw new Exception('Unexpected RPC: '.$method);
}
class ControlBoundary {
    public int $InstanceID=1;
    public bool $active=true;
    public bool $testing=false;
    public array $state=[];
    public string $status='';
    public array $confirmed=[];
    public function ReadAttributeBoolean($key) {return $key==='TestMode'?$this->testing:$this->active;}
    public function ReadAttributeString($key) {return 'auto';}
    public function WriteAttributeString($key,$value) {if ($key==='Status') $this->status=$value;}
    public function ReadPropertyInteger($key) {return 0;}
    public function State() {return $this->state;}
    public function StoreState($state) {$this->state=$state;}
    public function UpdateSeasonGate() {}
    public function Decision() {return ['season'=>'winter','reason'=>'test'];}
    public function Templates() {return [];}
    public function Zones() {return [1=>['Offline room'],2=>['Healthy room'],3=>['Third room']];}
    public function Plan($templates,$room,$season) {return [[[0,20]]];}
    public function RuntimePlan($room,$season,$live) {return ['plan'=>[[[0,20]]]];}
    public function ObserveLearning($room,$season) {}
    public function Hash($plan) {return hash('sha256',json_encode($plan));}
    public function Address($room) {return $room;}
    public function Backup($data,$label) {return 'fake-backup';}
    public function RecordControlHistory($room,$season,$runtime,$changed) {$this->confirmed[]=$room;}
    public function Configured() {return true;}
    public function SampleWeather() {}
    public function ResumeAfterStartup() {}
    public function View() {return [];}
    public function SendView($view) {}
    public function Simulate() {throw new Exception('Unexpected simulation');}
}
eval('class PersistentHarness extends ControlBoundary { private const SEASONS=["winter"=>"Winter"];'.$methods.'}');
$m=new PersistentHarness();
$m->Refresh();
check($m->active,'Readback failure leaves running choice active');
check($m->confirmed===[2,3],'A failed first room must not block subsequent rooms');
check(isset($m->state['controlErrors'][1])&&!isset($m->state['sent'][1]),'Failed confirmation remains an error, not a successful transfer');
check($writes===[1,2,3],'Each initial transfer issued once');
$failReadback=false;$m->Refresh();
check($writes===[1,2,3],'Retry reads already applied device plan without repeating the write');
check($m->state['controlErrors']===[]&&isset($m->state['sent'][1]),'Recovered device clears its error after confirmation');
$m->active=false;$before=$writes;$m->Refresh();
check(!$m->active&&$writes===$before,'Refresh respects personal pause');
$m->Fail(new Exception('failure while paused'));check(!$m->active,'Failure never reactivates a personal pause');
echo "OK: room isolation, persistent activation, uncertain write readback/recovery and personal pause.\n";
