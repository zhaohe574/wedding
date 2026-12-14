// 两份本地原型共用的虚构样本。阶段切换在页面内演算，不写入浏览器存储。
const W = {
  id:'W20261220',date:'2026.12.20',venue:'云庭酒店',hall:'星河厅',days:26,
  people:['林晨','陈曦','王女士'],roles:['新郎','新娘','代办人'],phones:['138****3210','186****6508','139****2802'],
  team:['王澈','李安','刘洋'],jobs:['主持人','婚礼管家','督导'],advisor:'周宁',
  orders:[
    {id:'8261',name:'婚礼主持',price:3980,fees:2600,pay:[[2,1000,'微信','11.06'],[1,1000,'微信','11.07']]},
    {id:'8262',name:'婚礼管家',price:2680,fees:1800,pay:[[0,2680,'线下','11.09']]},
    {id:'8263',name:'加项 · 迎宾督导',price:880,fees:600,pay:[[1,880,'微信','11.12']]}
  ],
  plan:[['10:30','接亲车队出发','林家 · 南门'],['11:20','抵达宴会厅','云庭酒店 · 星河厅'],['12:08','婚礼仪式','星河厅 · 主舞台'],['12:38','午宴开席','星河厅']],
  tasks:['确认仪式终版 V4','补充我的问卷','核对物资清单'],
  docs:['档期确认函','仪式终版 V4'],refund:'R1124',scoreRule:'本单计 1 次主评分，以最先审核通过者为准，另一方作补充印象展示',
  version:'V4',reviewers:['陈曦','林晨'],
  reviews:{primary:{reviewer:1,stars:4,status:'已通过'},supplement:{reviewer:0,stars:5,status:'待审核'}},
  privateComplaint:{id:'C1207',owner:0,status:'待客服核实'},
  execution:{active:'V3',candidate:'V4',signedBy:[0]},
  letter:{version:'V1',sentTo:[0,1],viewedBy:[0,1],confirmedBy:[0]}
}
const [groom,bride,agent]=W.people, couple=groom+' & '+bride
const sum=(xs,f)=>xs.reduce((a,x)=>a+f(x),0),paid=o=>sum(o.pay,x=>x[1])
const total=sum(W.orders,o=>o.price),received=sum(W.orders,paid)
const money=n=>'¥'+n.toLocaleString('en-US')
const icon=n=>'<i class="tn-icon-'+n+'" aria-hidden="true"></i>'
const tag=(s,t='info',i='clock')=>'<span class="tag '+t+'">'+icon(i)+s+'</span>'
const btn=(a,s,c='',attr='')=>'<button type="button" data-act="'+a+'" class="'+c+'" '+attr+'>'+s+'</button>'
const esc=x=>String(x).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;')
const $=s=>document.querySelector(s)
let vanish
function toast(msg){clearTimeout(vanish);$('#toast').textContent=msg;$('#toast').hidden=false;vanish=setTimeout(()=>$('#toast').hidden=true,2300)}
document.addEventListener('click',e=>{const b=e.target.closest('[data-act]');if(b&&!b.disabled)act(...b.dataset.act.split(':'))})
