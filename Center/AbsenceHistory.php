<?php
// Work on a runtime copy: stored seasonal plans remain editable and unchanged.
function scAbsencePlan(array $plan,string $season,string $name): array
{
    $reduced=scReducedPlan($plan,1.5);
    if ($season!=='autumn') return $reduced;
    foreach($reduced as &$day) foreach($day as &$point) {
        if (preg_match('/wohnzimmer|living/iu',$name)) $point[1]=max(18.0,$point[1]);
        elseif (preg_match('/schlafzimmer|bedroom/iu',$name)) $point[1]=14.0;
        else $point[1]=min(15.0,$point[1]);
    }
    unset($day,$point);
    return scValidatePlan($reduced);
}

trait AbsenceHistory
{
    public function MessageSink(int $TimeStamp,int $SenderID,int $Message,array $Data): void
    {
        if ($SenderID!==0||$Message!==IPS_KERNELSTARTED) return;
        // Persist both the running choice and mode through kernel restarts.
        // A personal pause must never be undone by a restart.
        $this->WriteAttributeBoolean('StartupPending',$this->ReadAttributeBoolean('Active'));
    }

    private function ResumeAfterStartup(): void
    {
        if (!$this->ReadAttributeBoolean('StartupPending')) return;
        $this->WriteAttributeBoolean('StartupPending',false);
        // Refresh subsequently runs Control only if still active. No new migration,
        // full-inventory activation, or automatic restart of a personal pause.
    }

    private function RecordControlHistory(int $room,string $season,array $runtime,bool $changed): void
    {
        if ($this->ReadAttributeBoolean('TestMode')) return;
        $zone=$this->Zones()[$room];$state=$this->State();$now=time();
        $id=$zone[3];$value=$this->Num($id);
        $updated=IPS_VariableExists($id)?(int)(IPS_GetVariable($id)['VariableUpdated']??0):0;
        $fresh=$value!==null&&$updated<=$now&&$now-$updated<=1200;
        $previous=$state['observedTargets'][$room]??null;
        $events=$state['reductionHistory']??[];
        $base=['at'=>$now,'room'=>$zone[0],'roomId'=>$room,'season'=>self::SEASONS[$season],
            'reason'=>$runtime['reason'],'to'=>$runtime['target']];
        if ($changed&&($season==='away'||($fresh&&$value>$runtime['target']))) {
            $events[]=$base+['kind'=>'planConfirmed','from'=>$fresh?$value:null];
        }
        // Fresh Symcon feedback confirms a setpoint, never the measured room temperature.
        if ($fresh&&$previous&&$updated>$previous['at']&&$now-$previous['at']<=1200
            &&$value<$previous['value']&&abs($value-$runtime['target'])<0.01) {
            $events[]=array_replace($base,['at'=>$updated,'kind'=>'targetObserved','from'=>$previous['value'],'to'=>$value]);
        }
        if ($fresh) $state['observedTargets'][$room]=['value'=>$value,'at'=>$updated];
        $state['reductionHistory']=array_slice($events,-200);
        $this->StoreState($state);
    }
}
